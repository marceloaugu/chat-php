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

// 1. Recuperar contexto relevante (RAG Simplificado)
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
        
        $sql_rag = "SELECT content FROM messages 
                    WHERE conversation_id = ? 
                    AND content != ?
                    AND (" . implode(" OR ", $clauses) . ") 
                    ORDER BY created_at DESC LIMIT 3";
        
        $stmt_rag = $pdo->prepare($sql_rag);
        $stmt_rag->execute(array_merge([$conversation_id, $prompt], $params));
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

// 2. Recuperar o modelo selecionado
$model = $_POST['model'] ?? ($is_ollama ? 'phi3:mini' : 'gpt-4o');

// 3. Salva a mensagem do usuário e seus anexos no banco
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

// 4. Recuperar histórico recente (últimas 6 mensagens) e seus anexos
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

// Parâmetro para ativar ou desativar o raciocínio
$think_param = $_POST['think'] ?? '1';
$think_enabled = ($think_param === '1' || $think_param === 'true');

// Identifica se é modelo da família de raciocínio (o1, o3, o4, deepseek-r1, qwen3/qwq)
$is_o_series = !$is_ollama && (bool)preg_match('/^(o1|o3|o4)/i', $model);
$is_qwen_reasoning = (stripos($model, 'qwen3') !== false) || (stripos($model, 'qwen-3') !== false) || (stripos($model, 'qwq') !== false);
$is_reasoning_model = $is_o_series || $is_qwen_reasoning || (stripos($model, 'r1') !== false) || (stripos($model, 'reasoner') !== false) || (stripos($model, 'reasoning') !== false) || (stripos($model, 'thinking') !== false);

// 5. Montar as mensagens (formato OpenAI; no modo Ollama são convertidas ao montar o payload)
$messages = [];
// Modelos o1/o3 utilizam papel 'developer', outros utilizam 'system'
$system_role = $is_o_series ? 'developer' : 'system';
$qwen_switch = (!$is_ollama && $is_qwen_reasoning && !$think_enabled) ? " /no_think" : "";

if (!empty($context_extra)) {
    $messages[] = ["role" => $system_role, "content" => "Você é um assistente útil. Use estas " . $context_extra . $qwen_switch];
} else if ($think_enabled) {
    $messages[] = ["role" => $system_role, "content" => "Você é um assistente prestativo e inteligente."];
} else {
    $messages[] = ["role" => $system_role, "content" => "Você é um assistente útil e direto ao ponto. Responda de forma concisa e sem raciocínio prévio." . $qwen_switch];
}

// Aloca o orçamento de imagens das mensagens mais recentes para as mais antigas
$remainingImageBudget = ATTACHMENT_MAX_HISTORY_IMAGES;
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
            $remainingImageBudget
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
    $data = ollama_build_payload($model, $messages, $think, $ollama_num_gpu, $ollama_num_ctx);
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

    // Para modelos que suportam parâmetro reasoning_effort (como o1, o3-mini)
    if ($is_o_series) {
        $data["reasoning_effort"] = $think_enabled ? "medium" : "low";
    }
}

$headers = [
    'Content-Type: application/json'
];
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

$processLine = function($rawLine) use (
    &$full_thinking, &$full_content, &$final_metrics, &$start_time, &$first_token_time, &$streamed_tokens_count,
    &$stream_error, $is_ollama, $emit, &$processLine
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
        foreach (ollama_to_stream_events($native) as $event) {
            $processLine('data: ' . json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        if (!empty($native['done'])) {
            $final_metrics = json_encode(ollama_metrics($native));
        }
        return;
    }

    // Repassa a linha SSE ao cliente
    $emit($line);

    $dataStr = $line;
    if (strpos($line, 'data:') === 0) {
        $dataStr = trim(substr($line, 5));
    }

    if ($dataStr === '[DONE]') {
        return;
    }

    $json = json_decode($dataStr, true);
    if ($json && is_array($json)) {
        // 1. Processa escolhas e deltas da resposta OpenAI (/v1/chat/completions)
        if (isset($json['choices'][0]['delta'])) {
            if ($first_token_time === null) {
                $first_token_time = microtime(true);
            }

            $delta = $json['choices'][0]['delta'];

            // Suporte para pensamento / raciocínio (OpenAI-compatible / DeepSeek / Ollama / Qwen / o1 / o3)
            $think_chunk = $delta['reasoning_content'] ?? $delta['reasoning'] ?? $delta['thought'] ?? $delta['thinking'] ?? '';
            if ($think_chunk !== '') {
                $full_thinking .= $think_chunk;
                $streamed_tokens_count++;
            }

            // Conteúdo normal da resposta
            if (isset($delta['content']) && $delta['content'] !== '') {
                $full_content .= $delta['content'];
                $streamed_tokens_count++;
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

            $final_metrics = json_encode([
                'eval_count' => $completion_tokens,
                'prompt_eval_count' => $prompt_tokens,
                'total_tokens' => $total_tokens,
                'total_sec' => $total_sec,
                'tok_per_sec' => $tok_per_sec
            ]);
        }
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

        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $chunk) use ($processChunk) {
            $processChunk($chunk);
            return strlen($chunk);
        });

        $exec_result = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $flushRemainingBuffer();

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
                $errMsg = $decodedErr['error']['message'] ?? $decodedErr['error'] ?? ("HTTP $httpCode retornado pela API");
                $error = is_string($errMsg) ? $errMsg : json_encode($errMsg);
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
        'tok_per_sec' => $tok_per_sec
    ]);

    // Envia evento de usage sintetizado para o frontend exibir as métricas ao finalizar
    $usageEvent = json_encode([
        'usage' => [
            'prompt_tokens' => 0,
            'completion_tokens' => $completion_tokens,
            'total_tokens' => $completion_tokens
        ]
    ]);
    echo "data: $usageEvent\n\n";
    echo "data: [DONE]\n\n";
    flush();
}

// 7. Salva a resposta da IA no banco de dados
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