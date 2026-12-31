<?php
// Desativa compressão do Apache/PHP e desliga buffers para streaming em tempo real
@ini_set('zlib.output_compression', 'Off');
@ini_set('output_buffering', 'Off');
if (function_exists('apache_setenv')) {
    @apache_setenv('no-gzip', '1');
}

require 'db.php';
require_once 'attachments.php';
require_once 'ollama.php';

$is_ollama = ($api_type === 'ollama');
$api_label = $is_ollama ? 'Ollama' : 'OpenAI';

/**
 * Decodifica JSON mesmo quando o servidor SSE dividiu uma sequência UTF-8 multi-byte entre chunks.
 * Escapa bytes brutos >= 0x80 em PUA (U+E080..U+E0FF), decodifica e restaura os bytes originais.
 */
function decode_json_preserving_raw_bytes(string $rawJson): ?array {
    $escaped = preg_replace_callback('/[\x80-\xFF]/', function($m) {
        return sprintf('\\uE0%02X', ord($m[0]));
    }, $rawJson);
    if ($escaped === null) {
        return null;
    }

    $decoded = json_decode($escaped, true);
    if (!is_array($decoded)) {
        return null;
    }

    $restore = function(&$value) use (&$restore) {
        if (is_string($value)) {
            $restored = preg_replace_callback('/\xEE([\x82\x83])([\x80-\xBF])/', function($m) {
                return chr(((ord($m[1]) & 0x03) << 6) | (ord($m[2]) & 0x3F));
            }, $value);
            if ($restored !== null) {
                $value = $restored;
            }
        } elseif (is_array($value)) {
            foreach ($value as &$item) {
                $restore($item);
            }
            unset($item);
        }
    };
    $restore($decoded);

    return $decoded;
}

/**
 * Separa um buffer de bytes em [prefixo_com_utf8_completo, cauda_utf8_incompleta].
 */
function split_complete_utf8(string $bytes): array {
    $len = strlen($bytes);
    if ($len === 0) {
        return ['', ''];
    }

    $i = $len - 1;
    $min = max(0, $len - 3);
    while ($i >= $min && (ord($bytes[$i]) & 0xC0) === 0x80) {
        $i--;
    }
    if ($i < $min) {
        return [$bytes, ''];
    }

    $lead = ord($bytes[$i]);
    if ($lead >= 0xC2 && $lead <= 0xDF) {
        $expected = 2;
    } elseif ($lead >= 0xE0 && $lead <= 0xEF) {
        $expected = 3;
    } elseif ($lead >= 0xF0 && $lead <= 0xF4) {
        $expected = 4;
    } else {
        return [$bytes, ''];
    }

    if (($len - $i) < $expected) {
        return [substr($bytes, 0, $i), substr($bytes, $i)];
    }

    return [$bytes, ''];
}

/**
 * Normaliza cercas de código Markdown (``` ou ~~~) quando o LLM cola abertura/fechamento
 * ao código ou texto adjacente (ex.: "</html```" ou "```### Título").
 */
function normalize_markdown_fences(string $text): string {
    if ($text === '' || (strpos($text, '```') === false && strpos($text, '~~~') === false)) {
        return $text;
    }

    $normalized = str_replace(["\r\n", "\r"], "\n", $text);
    $lines = explode("\n", $normalized);
    $out = [];

    $inCode = false;
    $fenceChar = '';
    $fenceLen = 0;
    $codeLang = '';

    foreach ($lines as $line) {
        if (!$inCode) {
            if (preg_match('/^[ ]{0,3}(`{3,}|~{3,})([^\n]*)$/', $line, $m)) {
                $char = $m[1][0];
                $info = $m[2];
                if ($char !== '`' || strpos($info, '`') === false) {
                    $inCode = true;
                    $fenceChar = $char;
                    $fenceLen = strlen($m[1]);
                    $tokens = preg_split('/\s+/', trim($info));
                    $codeLang = strtolower($tokens[0] ?? '');
                }
                $out[] = $line;
                continue;
            }

            if (preg_match('/^([^`\n]*\S)[ \t]*(`{3,})([a-zA-Z0-9_+#.-]+)[ \t]*$/', $line, $m)) {
                $out[] = $m[1];
                $out[] = $m[2] . $m[3];
                $inCode = true;
                $fenceChar = '`';
                $fenceLen = strlen($m[2]);
                $codeLang = strtolower($m[3]);
                continue;
            }

            $out[] = $line;
            continue;
        }

        $q = preg_quote($fenceChar, '/');
        $closeExact = '/^[ ]{0,3}' . $q . '{' . $fenceLen . ',}[ \t]*$/';
        if (preg_match($closeExact, $line)) {
            $out[] = $line;
            $inCode = false;
            $fenceChar = '';
            $fenceLen = 0;
            $codeLang = '';
            continue;
        }

        $closeAtEnd = '/^(.*\S)[ \t]*(' . $q . '{' . $fenceLen . ',})[ \t]*$/';
        if (preg_match($closeAtEnd, $line, $m)) {
            $out[] = $m[1];
            $out[] = $m[2];
            $inCode = false;
            $fenceChar = '';
            $fenceLen = 0;
            $codeLang = '';
            continue;
        }

        if ($codeLang !== 'markdown' && $codeLang !== 'md') {
            $closeAtStart = '/^[ ]{0,3}(' . $q . '{' . $fenceLen . ',})([ \t]*\S.*)$/';
            if (preg_match($closeAtStart, $line, $m) && !preg_match('/' . $q . '{' . $fenceLen . ',}/', $m[2])) {
                $out[] = $m[1];
                $out[] = ltrim($m[2]);
                $inCode = false;
                $fenceChar = '';
                $fenceLen = 0;
                $codeLang = '';
                continue;
            }
        }

        $out[] = $line;
    }

    return implode("\n", $out);
}

/**
 * Remove caracteres de substituição (U+FFFD) e seletores de variação órfãos (U+FE0F/U+200D),
 * preservando emojis válidos e indentação de listas Markdown.
 */
function sanitize_model_output(string $text): string {
    if ($text === '') {
        return '';
    }

    if (function_exists('mb_scrub')) {
        $text = mb_scrub($text, 'UTF-8');
    }

    $patterns = [
        '/([ \t])\x{FFFD}+[\x{FE0F}\x{200D}]*[ \t]+/u' => '$1',
        '/(^|\n)\x{FFFD}+[\x{FE0F}\x{200D}]*[ \t]*/u' => '$1',
        '/\x{FFFD}+[\x{FE0F}\x{200D}]*/u'             => '',
        '/(^|[\s#*\->])\x{FE0F}+/um'                   => '$1',
    ];
    foreach ($patterns as $pattern => $replacement) {
        $cleaned = preg_replace($pattern, $replacement, $text);
        if ($cleaned !== null) {
            $text = $cleaned;
        }
    }

    return normalize_markdown_fences($text);
}

set_time_limit(0);
ignore_user_abort(true);

// Detecta estouro de post_max_size (PHP esvazia $_POST e $_FILES silenciosamente)
if (
    ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && empty($_POST)
    && empty($_FILES)
    && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
) {
    http_response_code(413);
    header('Content-Type: application/json');
    echo json_encode(["error" => "O tamanho total dos arquivos excede o limite permitido pelo servidor (post_max_size)."]);
    exit;
}

$prompt = trim((string)($_POST['prompt'] ?? ''));
$conversation_id = isset($_POST['conversation_id']) ? (int)$_POST['conversation_id'] : 0;

$uploadedAttachments = [];
if (isset($_FILES['attachments'])) {
    $uploadResult = validate_and_store_attachments($_FILES['attachments']);
    if (!$uploadResult['ok']) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(["error" => $uploadResult['error']]);
        exit;
    }
    $uploadedAttachments = $uploadResult['attachments'];
}

if ($conversation_id <= 0) {
    if (!empty($uploadedAttachments)) {
        delete_attachment_files(array_column($uploadedAttachments, 'stored_name'));
    }
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(["error" => "ID da conversa ausente ou inválido."]);
    exit;
}

if ($prompt === '' && empty($uploadedAttachments)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(["error" => "Envie uma mensagem ou anexe ao menos um arquivo."]);
    exit;
}

// 1. Recuperar o modelo selecionado
$model = $_POST['model'] ?? ($is_ollama ? 'phi3:mini' : 'gpt-4o');

// 2. Salva a mensagem do usuário e seus anexos no banco
try {
    $stmt = $pdo->prepare("INSERT INTO messages (conversation_id, role, model, content) VALUES (?, 'user', ?, ?)");
    $stmt->execute([$conversation_id, $model, $prompt]);
    $user_message_id = (int)$pdo->lastInsertId();

    if (!empty($uploadedAttachments)) {
        $stmtAtt = $pdo->prepare(
            "INSERT INTO message_attachments (message_id, conversation_id, original_name, stored_name, mime_type, file_size, attachment_type, extracted_text)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($uploadedAttachments as $att) {
            $stmtAtt->execute([
                $user_message_id,
                $conversation_id,
                $att['original_name'],
                $att['stored_name'],
                $att['mime_type'],
                $att['file_size'],
                $att['attachment_type'],
                $att['extracted_text'],
            ]);
        }
    }

    // Atualiza o título da conversa se for a primeira mensagem
    $title_source = $prompt !== '' ? $prompt : ('📎 ' . $uploadedAttachments[0]['original_name']);
    $stmt_title = $pdo->prepare("UPDATE conversations SET title = SUBSTRING(?, 1, 30) WHERE id = ? AND title = 'Nova Conversa'");
    $stmt_title->execute([$title_source, $conversation_id]);
} catch (\PDOException $e) {
    if (!empty($uploadedAttachments)) {
        delete_attachment_files(array_column($uploadedAttachments, 'stored_name'));
    }
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["error" => "Erro ao salvar mensagem e anexos no banco de dados."]);
    exit;
}

// 3. Recuperar histórico recente (últimas 6 mensagens) e seus anexos
$stmt_hist = $pdo->prepare("SELECT id, role, content FROM messages WHERE conversation_id = ? ORDER BY id DESC LIMIT 6");
$stmt_hist->execute([$conversation_id]);
$history = array_reverse($stmt_hist->fetchAll());

$historyAttachments = [];
$historyIds = array_map(function($m) { return (int)$m['id']; }, $history);
if (!empty($historyIds)) {
    $placeholders = implode(',', array_fill(0, count($historyIds), '?'));
    $stmtHistAtt = $pdo->prepare(
        "SELECT id, message_id, original_name, stored_name, mime_type, file_size, attachment_type, extracted_text
         FROM message_attachments
         WHERE message_id IN ($placeholders)
         ORDER BY id ASC"
    );
    $stmtHistAtt->execute($historyIds);
    foreach ($stmtHistAtt->fetchAll() as $attRow) {
        $mid = (int)$attRow['message_id'];
        $historyAttachments[$mid][] = $attRow;
    }
}

// 4. Recuperar contexto relevante fora do histórico recente (RAG Simplificado sem duplicação)
$context_extra = "";
if ($prompt !== '') {
    $words = explode(' ', preg_replace('/[^a-zA-Z0-9áàâãéèêíïóôõöúçñ ]/u', '', $prompt));
    $keywords = array_filter($words, function($w) { return mb_strlen($w) > 3; });

    if (!empty($keywords)) {
        $clauses = [];
        $params = [];
        foreach ($keywords as $word) {
            $clauses[] = "content LIKE ?";
            $params[] = "%$word%";
        }

        $excludeSql = "";
        $excludeParams = [];
        if (!empty($historyIds)) {
            $excludePlaceholders = implode(',', array_fill(0, count($historyIds), '?'));
            $excludeSql = "AND id NOT IN ($excludePlaceholders)";
            $excludeParams = $historyIds;
        }

        $sql_rag = "SELECT content FROM messages 
                    WHERE conversation_id = ? 
                    $excludeSql
                    AND content != ?
                    AND (" . implode(" OR ", $clauses) . ") 
                    ORDER BY created_at DESC LIMIT 3";

        $stmt_rag = $pdo->prepare($sql_rag);
        $stmt_rag->execute(array_merge([$conversation_id], $excludeParams, [$prompt], $params));
        $related_messages = $stmt_rag->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($related_messages)) {
            $cleaned_related = [];
            foreach ($related_messages as $rm) {
                $cleaned = trim(preg_replace('/<think>[\s\S]*?<\/think>/i', '', $rm));
                if (!empty($cleaned)) {
                    $cleaned_related[] = $cleaned;
                }
            }
            if (!empty($cleaned_related)) {
                $context_extra = "Informações relevantes de mensagens anteriores:\n- " . implode("\n- ", $cleaned_related) . "\n\n";
            }
        }
    }
}

// Parâmetro para ativar ou desativar o raciocínio
$think_param = $_POST['think'] ?? '1';
$think_enabled = ($think_param === '1' || $think_param === 'true');

// Identifica provedor Pantheon (owned_by === "pantheon" em /v1/models) para usar recursos nativos
$provider_param = strtolower(trim((string)($_POST['provider'] ?? '')));
$is_pantheon = (!$is_ollama && $provider_param === 'pantheon');
$think_history_support = strtolower(trim((string)($_POST['think_history_support'] ?? '')));

// Identifica se é modelo da família de raciocínio (o1, o3, o4, deepseek-r1, qwen3/qwq)
$is_o_series = !$is_ollama && (bool)preg_match('/^(o1|o3|o4)/i', $model);
$is_qwen_reasoning = (stripos($model, 'qwen3') !== false) || (stripos($model, 'qwen-3') !== false) || (stripos($model, 'qwq') !== false);
$is_reasoning_model = $is_o_series || $is_qwen_reasoning || (stripos($model, 'r1') !== false) || (stripos($model, 'reasoner') !== false) || (stripos($model, 'reasoning') !== false) || (stripos($model, 'thinking') !== false);

// 5. Montar as mensagens (formato OpenAI; no modo Ollama são convertidas ao montar o payload)
$messages = [];
// Modelos o1/o3 utilizam papel 'developer', outros utilizam 'system'
$system_role = $is_o_series ? 'developer' : 'system';
// Pantheon controla raciocínio via enable_thinking nativo, mantendo o system prompt estável para prefix cache
$qwen_switch = (!$is_ollama && !$is_pantheon && $is_qwen_reasoning && !$think_enabled) ? " /no_think" : "";

if ($is_pantheon) {
    $formatting_guidelines = "\n\nRegras obrigatórias de formatação:\n"
        . "- Use Markdown limpo: títulos (##, ###), parágrafos curtos, listas com marcadores ou numeradas, negrito e blocos de código cercados (``` em linhas isoladas, nunca colado ao texto).\n"
        . "- PROIBIDO usar tabelas Markdown (não use linhas com barras verticais nem separadores de colunas). Para qualquer comparação, resumo ou ficha técnica, use exclusivamente listas com marcadores e subitens em negrito.\n"
        . "- Evite excesso de emojis decorativos, nunca repita nem reescreva a resposta do início e finalize de forma direta.";
} else {
    $formatting_guidelines = " Formate sempre em Markdown bem estruturado: use títulos hierárquicos (##, ###), listas com marcadores ou numeradas, negrito para termos-chave, blocos de código cercados com a linguagem indicada (sempre abra e feche ``` em linhas isoladas, nunca colado ao código ou texto) e tabelas GFM válidas com separadores curtos (use |---|---|---| sem repetir dezenas de traços ou espaços para alinhar colunas, mantendo cada linha em sua própria linha e todas as colunas completas). Evite excesso de emojis decorativos e conclua todas as seções e tabelas iniciadas.";
}

if (!empty($context_extra)) {
    $system_content = "Você é um assistente útil e claro." . $formatting_guidelines . " Use estas " . $context_extra . $qwen_switch;
} else if ($think_enabled) {
    $system_content = "Você é um assistente prestativo e inteligente." . $formatting_guidelines;
} else {
    $system_content = "Você é um assistente útil e direto ao ponto. Responda de forma concisa e sem raciocínio prévio." . $formatting_guidelines . $qwen_switch;
}
$messages[] = ["role" => $system_role, "content" => $system_content];

// Aloca o orçamento de imagens das mensagens mais recentes para as mais antigas
$remainingImageBudget = ATTACHMENT_MAX_HISTORY_IMAGES;
$allowImageParts = ($is_ollama || !$is_pantheon);
$builtUserContents = [];
for ($i = count($history) - 1; $i >= 0; $i--) {
    $msg = $history[$i];
    if ($msg['role'] === 'user') {
        $mid = (int)$msg['id'];
        $msgAtts = $historyAttachments[$mid] ?? [];
        $builtUserContents[$mid] = build_openai_user_content(
            (string)$msg['content'],
            $msgAtts,
            ($mid === $user_message_id),
            $is_ollama ? $ollama_host : $openai_base_url,
            $remainingImageBudget,
            $allowImageParts
        );
    }
}

foreach ($history as $msg) {
    if ($msg['role'] === 'user') {
        $mid = (int)$msg['id'];
        $messages[] = ["role" => "user", "content" => $builtUserContents[$mid] ?? (string)$msg['content']];
    } else {
        $clean_content = preg_replace('/<think>[\s\S]*?<\/think>/i', '', (string)$msg['content']);
        $clean_content = trim((string)$clean_content);
        $messages[] = ["role" => $msg['role'], "content" => $clean_content !== '' ? $clean_content : (string)$msg['content']];
    }
}

// 6. Montar o payload conforme o tipo de API
if ($is_ollama) {
    $url = "$ollama_host/api/chat";
    // Modelos sem raciocínio recusam o parâmetro "think"; por isso só é enviado quando faz sentido
    $think = ($think_enabled || $is_reasoning_model) ? $think_enabled : null;
    $data = ollama_build_payload(
        $model,
        $messages,
        $think,
        $ollama_num_gpu,
        $ollama_num_ctx,
        $api_max_tokens,
        $api_temperature,
        $api_top_p,
        $api_top_k,
        $api_presence_penalty,
        $api_frequency_penalty
    );
} else {
    $url = "$openai_base_url/chat/completions";
    $data = [
        "model" => $model,
        "messages" => $messages,
        "stream" => true,
        "stream_options" => [
            "include_usage" => true
        ]
    ];

    if ($api_max_tokens > 0) {
        $data["max_tokens"] = $api_max_tokens;
    }

    // Parâmetros de amostragem opcionais (modelos o1/o3/o4 rejeitam temperature/top_p)
    if (!$is_o_series) {
        if ($api_temperature !== null) {
            $data["temperature"] = $api_temperature;
        }
        if ($api_top_p !== null) {
            $data["top_p"] = $api_top_p;
        }
        if ($api_top_k > 0 && stripos($openai_base_url, 'api.openai.com') === false) {
            $data["top_k"] = $api_top_k;
        }
        if ($api_presence_penalty !== null) {
            $data["presence_penalty"] = $api_presence_penalty;
        }
        if ($api_frequency_penalty !== null) {
            $data["frequency_penalty"] = $api_frequency_penalty;
        }
    }

    // Campos nativos do Pantheon (evita erros 400 na OpenAI oficial e em outros servidores /v1)
    if ($is_pantheon) {
        if ($pantheon_session_cache) {
            $data["session_id"] = "chat-php-conv-" . $conversation_id;
            if ($think_history_support === 'drop_last') {
                $data["think_history"] = "drop_last";
            }
        }
        $data["enable_thinking"] = $think_enabled;
        if ($think_enabled && $api_reasoning_budget > 0) {
            $data["reasoning_budget"] = $api_reasoning_budget;
        }
    }

    // Para modelos que suportam parâmetro reasoning_effort (como o1, o3-mini)
    if ($is_o_series) {
        $data["reasoning_effort"] = $think_enabled ? "medium" : "low";
    }
}

$headers = [
    'Content-Type: application/json',
    'Expect:'
];
if ($is_pantheon && $pantheon_session_cache) {
    $headers[] = 'X-Session-Id: chat-php-conv-' . $conversation_id;
}
if (!$is_ollama && !empty($openai_api_key)) {
    $headers[] = 'Authorization: Bearer ' . $openai_api_key;
}

// Configura cabeçalhos SSE para streaming
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');
header('Content-Encoding: none');

while (ob_get_level() > 0) {
    ob_end_clean();
}
ob_implicit_flush(1);

// Padding inicial para flush imediato do Apache/Nginx
echo ":" . str_repeat(" ", 2048) . "\n\n";
flush();

$full_thinking = "";
$full_content = "";
$final_metrics = null;
$finish_reason = null;
$utf8_buf_content = "";
$utf8_buf_think = "";
$utf8_think_key = "reasoning_content";
$start_time = microtime(true);
$first_token_time = null;
$streamed_tokens_count = 0;
$buffer = "";
$stream_error = null;

// Envia um trecho ao navegador; o comentário SSE de 2 KB força o flush imediato no Apache/Windows
$emit = function($text) {
    echo $text . "\n";
    echo ":" . str_repeat(" ", 2048) . "\n\n";
    if (ob_get_level() > 0) @ob_flush();
    flush();
};

// Descarrega bytes UTF-8 pendentes (ex.: sequência incompleta no fim do stream)
$flushUtf8Buffers = function() use (
    &$utf8_buf_content, &$utf8_buf_think, &$utf8_think_key,
    &$full_content, &$full_thinking, $emit
) {
    if ($utf8_buf_think === '' && $utf8_buf_content === '') {
        return;
    }

    $delta = [];
    if ($utf8_buf_think !== '') {
        $flushedThink = sanitize_model_output($utf8_buf_think);
        $utf8_buf_think = '';
        if ($flushedThink !== '') {
            $full_thinking .= $flushedThink;
            $delta[$utf8_think_key] = $flushedThink;
        }
    }
    if ($utf8_buf_content !== '') {
        $flushedContent = sanitize_model_output($utf8_buf_content);
        $utf8_buf_content = '';
        if ($flushedContent !== '') {
            $full_content .= $flushedContent;
            $delta['content'] = $flushedContent;
        }
    }
    if (!empty($delta)) {
        $event = ['choices' => [['index' => 0, 'delta' => $delta]]];
        $emit('data: ' . json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
};

$processLine = function($rawLine) use (
    &$full_thinking, &$full_content, &$final_metrics, &$finish_reason,
    &$utf8_buf_content, &$utf8_buf_think, &$utf8_think_key,
    &$start_time, &$first_token_time, &$streamed_tokens_count,
    &$stream_error, $is_ollama, $emit, $flushUtf8Buffers, &$processLine
) {
    $line = trim($rawLine);
    if ($line === '' || strpos($line, ':') === 0) return;

    // API nativa do Ollama: cada linha é um JSON, convertido para o formato OpenAI e processado como tal
    if ($is_ollama && strpos($line, 'data:') !== 0) {
        $native = json_decode($line, true);
        if (!is_array($native)) return;
        if (!empty($native['error'])) {
            $stream_error = is_string($native['error']) ? $native['error'] : json_encode($native['error']);
            return;
        }
        if (!empty($native['done_reason'])) {
            $finish_reason = (string)$native['done_reason'];
        }
        foreach (ollama_to_stream_events($native) as $event) {
            $processLine('data: ' . json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        if (!empty($native['done'])) {
            $final_metrics = json_encode(ollama_metrics($native));
        }
        return;
    }

    $dataStr = $line;
    if (strpos($line, 'data:') === 0) {
        $dataStr = trim(substr($line, 5));
    }

    if ($dataStr === '[DONE]') {
        $flushUtf8Buffers();
        $emit($line);
        return;
    }

    $usedRawRecovery = false;
    $json = json_decode($dataStr, true);
    if (!is_array($json) && json_last_error() === JSON_ERROR_UTF8) {
        $json = decode_json_preserving_raw_bytes($dataStr);
        $usedRawRecovery = is_array($json);
    }

    if (!$json || !is_array($json)) {
        $emit($line);
        return;
    }

    $shouldReemit = $usedRawRecovery;
    $choiceFinishReason = null;
    $thinkKeyPresent = null;

    // 1. Processa escolhas e deltas da resposta OpenAI (/v1/chat/completions)
    if (isset($json['choices'][0]) && is_array($json['choices'][0])) {
        if (isset($json['choices'][0]['finish_reason']) && $json['choices'][0]['finish_reason'] !== null && $json['choices'][0]['finish_reason'] !== '') {
            $choiceFinishReason = (string)$json['choices'][0]['finish_reason'];
            $finish_reason = $choiceFinishReason;
        }

        if (isset($json['choices'][0]['delta']) && is_array($json['choices'][0]['delta'])) {
            if ($first_token_time === null) {
                $first_token_time = microtime(true);
            }

            $delta = &$json['choices'][0]['delta'];

            // Identifica chave de pensamento / raciocínio (OpenAI-compatible / DeepSeek / Ollama / Qwen / o1 / o3)
            foreach (['reasoning_content', 'reasoning', 'thought', 'thinking'] as $tk) {
                if (array_key_exists($tk, $delta) && is_string($delta[$tk])) {
                    $thinkKeyPresent = $tk;
                    $utf8_think_key = $tk;
                    break;
                }
            }

            if ($thinkKeyPresent !== null && ($delta[$thinkKeyPresent] !== '' || $utf8_buf_think !== '')) {
                if ($usedRawRecovery || $utf8_buf_think !== '') {
                    $shouldReemit = true;
                    $combinedThink = $utf8_buf_think . $delta[$thinkKeyPresent];
                    list($completeThink, $utf8_buf_think) = split_complete_utf8($combinedThink);
                    if ($completeThink !== '' && !mb_check_encoding($completeThink, 'UTF-8') && function_exists('mb_scrub')) {
                        $completeThink = mb_scrub($completeThink, 'UTF-8');
                    }
                    $delta[$thinkKeyPresent] = $completeThink;
                    $thinkChunk = $completeThink;
                } else {
                    $thinkChunk = $delta[$thinkKeyPresent];
                }

                if ($thinkChunk !== '') {
                    $full_thinking .= $thinkChunk;
                    $streamed_tokens_count++;
                }
            }

            // Conteúdo normal da resposta
            if (array_key_exists('content', $delta) && is_string($delta['content']) && ($delta['content'] !== '' || $utf8_buf_content !== '')) {
                if ($usedRawRecovery || $utf8_buf_content !== '') {
                    $shouldReemit = true;
                    $combinedContent = $utf8_buf_content . $delta['content'];
                    list($completeContent, $utf8_buf_content) = split_complete_utf8($combinedContent);
                    if ($completeContent !== '' && !mb_check_encoding($completeContent, 'UTF-8') && function_exists('mb_scrub')) {
                        $completeContent = mb_scrub($completeContent, 'UTF-8');
                    }
                    $delta['content'] = $completeContent;
                    $contentChunk = $completeContent;
                } else {
                    $contentChunk = $delta['content'];
                }

                if ($contentChunk !== '') {
                    $full_content .= $contentChunk;
                    $streamed_tokens_count++;
                }
            }

            unset($delta);
        }
    }

    // 2. Processa estatísticas de uso (stream_options: include_usage)
    if (isset($json['usage']) && is_array($json['usage'])) {
        $now = microtime(true);
        $total_sec = round($now - $start_time, 2);
        $gen_sec = ($first_token_time !== null) ? round($now - $first_token_time, 2) : $total_sec;

        $prompt_tokens = $json['usage']['prompt_tokens'] ?? 0;
        $completion_tokens = $json['usage']['completion_tokens'] ?? $streamed_tokens_count;
        $total_tokens = $json['usage']['total_tokens'] ?? ($prompt_tokens + $completion_tokens);

        $tok_per_sec = ($gen_sec > 0.05 && $completion_tokens > 0) ? round($completion_tokens / $gen_sec, 1) : 0;

        $metricsData = [
            'eval_count' => $completion_tokens,
            'prompt_eval_count' => $prompt_tokens,
            'total_tokens' => $total_tokens,
            'total_sec' => $total_sec,
            'tok_per_sec' => $tok_per_sec,
            'finish_reason' => $finish_reason
        ];
        if (isset($json['usage']['prompt_tokens_details']['cached_tokens']) && is_numeric($json['usage']['prompt_tokens_details']['cached_tokens'])) {
            $metricsData['cached_tokens'] = (int)$json['usage']['prompt_tokens_details']['cached_tokens'];
        }
        if (isset($json['usage']['kv_used']) && is_numeric($json['usage']['kv_used'])) {
            $metricsData['kv_used'] = (int)$json['usage']['kv_used'];
        }
        if (isset($json['usage']['kv_cap']) && is_numeric($json['usage']['kv_cap'])) {
            $metricsData['kv_cap'] = (int)$json['usage']['kv_cap'];
        }
        if (isset($json['usage']['resume']) && is_string($json['usage']['resume']) && $json['usage']['resume'] !== '') {
            $metricsData['resume'] = $json['usage']['resume'];
        }
        if (isset($json['usage']['prefill_tokens']) && is_numeric($json['usage']['prefill_tokens'])) {
            $metricsData['prefill_tokens'] = (int)$json['usage']['prefill_tokens'];
        }

        $final_metrics = json_encode($metricsData);
    }

    // Repassa a linha SSE (re-codificada em UTF-8 válido quando houve buffer/recuperação)
    if ($shouldReemit) {
        $reDelta = $json['choices'][0]['delta'] ?? [];
        $hasUsefulDelta = (
            (isset($reDelta['content']) && $reDelta['content'] !== '')
            || (isset($reDelta['role']) && $reDelta['role'] !== '')
            || !empty($reDelta['tool_calls'])
            || ($thinkKeyPresent !== null && isset($reDelta[$thinkKeyPresent]) && $reDelta[$thinkKeyPresent] !== '')
        );
        $hasMeta = ($choiceFinishReason !== null || (isset($json['usage']) && is_array($json['usage'])));
        if ($hasUsefulDelta || $hasMeta) {
            $emit('data: ' . json_encode($json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }
    } else {
        $emit($line);
    }

    if ($choiceFinishReason !== null) {
        $flushUtf8Buffers();
    }
};

$processChunk = function($chunk) use (&$buffer, $processLine) {
    $buffer .= $chunk;
    $lines = explode("\n", $buffer);
    $buffer = array_pop($lines);
    foreach ($lines as $line) {
        $processLine($line);
    }
};

$flushRemainingBuffer = function() use (&$buffer, $processLine) {
    if (trim($buffer) !== '') {
        $rem = $buffer;
        $buffer = '';
        $processLine($rem);
    }
};

// Executa a requisição com streaming. Retorna null em caso de sucesso ou a mensagem de erro.
$executeStream = function($requestData) use (
    $url, $headers, $api_label, $api_timeout, $processChunk, $flushRemainingBuffer, &$stream_error
) {
    $stream_error = null;
    $timeout_message = "o modelo ficou $api_timeout segundos sem enviar dados. "
        . "Arquivos longos demoram mais para serem lidos: aumente API_TIMEOUT no .env, envie um arquivo menor ou use um modelo mais leve.";
    // Comentário SSE periódico: evita que Apache/Nginx encerrem a conexão enquanto o modelo lê o arquivo
    $last_ping = microtime(true);
    $keepAlive = function() use (&$last_ping) {
        if (microtime(true) - $last_ping >= 10) {
            $last_ping = microtime(true);
            echo ": aguardando\n\n";
            flush();
        }
    };
    $payload = json_encode($requestData, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($payload === false) {
        return "Falha ao codificar requisição: " . json_last_error_msg();
    }

    $error = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        // Limite por inatividade (menos de 1 byte/s), e não pela duração total da resposta
        curl_setopt($ch, CURLOPT_TIMEOUT, 0);
        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1);
        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, $api_timeout);
        curl_setopt($ch, CURLOPT_NOPROGRESS, false);
        curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function() use ($keepAlive) {
            $keepAlive();
            return 0;
        });
        curl_setopt($ch, CURLOPT_TCP_NODELAY, 1);
        curl_setopt($ch, CURLOPT_BUFFERSIZE, 128);

        $rawErrorBody = '';
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $chunk) use ($processChunk, &$rawErrorBody) {
            $curHttpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($curHttpCode >= 400) {
                if (strlen($rawErrorBody) < 65536) {
                    $rawErrorBody .= substr($chunk, 0, 65536 - strlen($rawErrorBody));
                }
            } else {
                $processChunk($chunk);
            }
            return strlen($chunk);
        });

        $exec_result = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $flushRemainingBuffer();

        if ($httpCode >= 400 && $rawErrorBody !== '') {
            $decodedErr = json_decode($rawErrorBody, true);
            if (is_array($decodedErr)) {
                $errMsg = $decodedErr['error']['message'] ?? $decodedErr['error'] ?? $decodedErr['detail'] ?? trim($rawErrorBody);
            } else {
                $errMsg = trim($rawErrorBody);
            }
            $stream_error = is_string($errMsg) ? $errMsg : json_encode($errMsg, JSON_UNESCAPED_UNICODE);
        }

        if ($exec_result === false || $httpCode >= 400) {
            $error = $stream_error ?? (curl_errno($ch) === CURLE_OPERATION_TIMEDOUT && curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0
                ? $timeout_message
                : curl_error($ch));
            if ($httpCode >= 400 && empty($error)) {
                $error = "HTTP $httpCode retornado pela API $api_label";
            }
        }

        curl_close($ch);
    } else {
        // Fallback via socket TCP/SSL direto sem buffer de 8KB para streaming instantâneo no XAMPP sem cURL
        $parsed = parse_url($url);
        $scheme = strtolower($parsed['scheme'] ?? 'http');
        $host = $parsed['host'] ?? '127.0.0.1';
        $port = $parsed['port'] ?? ($scheme === 'https' ? 443 : 80);
        $path = ($parsed['path'] ?? '/') . (isset($parsed['query']) ? '?' . $parsed['query'] : '');
        $transport = ($scheme === 'https') ? 'ssl' : 'tcp';

        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client("$transport://$host:$port", $errno, $errstr, 10);

        if (!$fp && ($host === '127.0.0.1' || $host === 'localhost')) {
            $altHost = ($host === '127.0.0.1') ? 'localhost' : '127.0.0.1';
            $fp = @stream_socket_client("$transport://$altHost:$port", $errno, $errstr, 10);
        }

        if (!$fp) {
            $error = "não foi possível conectar em $url: $errstr ($errno)";
        } else {
            if (function_exists('stream_set_read_buffer')) {
                @stream_set_read_buffer($fp, 0);
            }
            if (function_exists('stream_set_chunk_size')) {
                @stream_set_chunk_size($fp, 64);
            }

            // HTTP/1.0 evita chunked transfer encoding e entrega cada linha data: imediatamente
            $req = "POST $path HTTP/1.0\r\n"
                 . "Host: $host:$port\r\n"
                 . implode("\r\n", $headers) . "\r\n"
                 . "Content-Length: " . strlen($payload) . "\r\n"
                 . "Connection: close\r\n\r\n"
                 . $payload;
            $totalLen = strlen($req);
            $totalWritten = 0;
            while ($totalWritten < $totalLen) {
                $written = fwrite($fp, substr($req, $totalWritten));
                if ($written === false || $written === 0) {
                    break;
                }
                $totalWritten += $written;
            }

            // Espera a próxima linha sem bloquear por muito tempo; retorna false ao esgotar API_TIMEOUT
            $timed_out = false;
            stream_set_timeout($fp, 5);
            $readLine = function() use ($fp, $api_timeout, $keepAlive, &$timed_out) {
                $waiting_since = microtime(true);
                $partial = '';
                while (true) {
                    $piece = fgets($fp, 1024);
                    if ($piece !== false) {
                        $partial .= $piece;
                        if (substr($piece, -1) === "\n" || strlen($piece) >= 1023) return $partial;
                        $waiting_since = microtime(true);
                    }
                    if (feof($fp)) return $partial !== '' ? $partial : false;
                    if (microtime(true) - $waiting_since >= $api_timeout) {
                        $timed_out = true;
                        return false;
                    }
                    $keepAlive();
                }
            };

            // Lê cabeçalhos HTTP da resposta
            $httpCode = 0;
            while (!feof($fp)) {
                $hdrLine = $readLine();
                if ($hdrLine === false) break;
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $hdrLine, $m)) {
                    $httpCode = (int)$m[1];
                }
                if (rtrim($hdrLine, "\r\n") === '') {
                    break; // Fim dos headers HTTP
                }
            }

            // Lê o corpo linha por linha em tempo real
            $rawErrorBody = '';
            while (!$timed_out && !feof($fp)) {
                $line = $readLine();
                if ($line === false) break;
                if ($httpCode >= 400) {
                    $rawErrorBody .= $line;
                } else {
                    $processChunk($line);
                }
            }
            $flushRemainingBuffer();
            fclose($fp);

            if ($timed_out) {
                $error = $timeout_message;
            } elseif ($httpCode >= 400) {
                $decodedErr = json_decode($rawErrorBody, true);
                $errMsg = $decodedErr['error']['message'] ?? $decodedErr['error'] ?? $decodedErr['detail'] ?? ("HTTP $httpCode retornado pela API");
                $error = is_string($errMsg) ? $errMsg : json_encode($errMsg, JSON_UNESCAPED_UNICODE);
            }
        }
    }

    return $error ?? $stream_error;
};

$request_error = $executeStream($data);

// Se o modelo do Ollama não aceitar o parâmetro "think", refaz a chamada sem ele
if (
    $is_ollama && $request_error !== null && array_key_exists('think', $data)
    && stripos($request_error, 'think') !== false
    && $full_content === '' && $full_thinking === ''
) {
    unset($data['think']);
    $request_error = $executeStream($data);
}

$flushUtf8Buffers();

if ($request_error !== null) {
    $emit('data: ' . json_encode(["error" => "Erro na API $api_label: $request_error"], JSON_INVALID_UTF8_SUBSTITUTE));
}

// Se o servidor não enviou o bloco 'usage' no stream, calcula métricas com base nos tokens recebidos
if ($final_metrics === null && ($full_content !== '' || $full_thinking !== '')) {
    $now = microtime(true);
    $total_sec = round($now - $start_time, 2);
    $gen_sec = ($first_token_time !== null) ? round($now - $first_token_time, 2) : $total_sec;
    $completion_tokens = max(1, $streamed_tokens_count);
    $tok_per_sec = ($gen_sec > 0.05) ? round($completion_tokens / $gen_sec, 1) : 0;

    $final_metrics = json_encode([
        'eval_count' => $completion_tokens,
        'prompt_eval_count' => 0,
        'total_tokens' => $completion_tokens,
        'total_sec' => $total_sec,
        'tok_per_sec' => $tok_per_sec,
        'finish_reason' => $finish_reason
    ]);

    // Envia evento de usage sintetizado para o frontend exibir as métricas ao finalizar
    $usageEvent = json_encode([
        'usage' => [
            'prompt_tokens' => 0,
            'completion_tokens' => $completion_tokens,
            'total_tokens' => $completion_tokens
        ],
        'finish_reason' => $finish_reason
    ]);
    echo "data: $usageEvent\n\n";
    echo "data: [DONE]\n\n";
    flush();
}

// 7. Salva a resposta da IA no banco de dados (higienizada contra U+FFFD e seletores órfãos)
$full_thinking = sanitize_model_output($full_thinking);
$full_content = sanitize_model_output($full_content);

$full_response = "";
if (!empty($full_thinking)) {
    if (stripos($full_content, '<think>') === false && stripos($full_content, '</think>') === false) {
        $full_response = "<think>\n" . trim($full_thinking) . "\n</think>\n\n" . $full_content;
    } else {
        $full_response = $full_content;
    }
} elseif (stripos($full_content, '<think>') === false && stripos($full_content, '</think>') !== false) {
    // Caso o servidor já tenha incluído <think> no template de prompt e emitido apenas ...</think>
    $full_response = "<think>\n" . ltrim($full_content);
} else {
    $full_response = $full_content;
}

if (!empty($full_response)) {
    try {
        $stmt = $pdo->prepare("INSERT INTO messages (conversation_id, role, model, content, metrics) VALUES (?, 'assistant', ?, ?, ?)");
        $stmt->execute([$conversation_id, $model, $full_response, $final_metrics]);
    } catch (\PDOException $e) {
        $stmt = $pdo->prepare("INSERT INTO messages (conversation_id, role, model, content) VALUES (?, 'assistant', ?, ?)");
        $stmt->execute([$conversation_id, $model, $full_response]);
    }
}
?>