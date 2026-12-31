<?php
/**
 * Integração com a API nativa do Ollama (/api/chat, /api/tags, /api/ps, /api/generate).
 * Usado quando API_TYPE=ollama. As respostas são convertidas para o mesmo formato do modo OpenAI,
 * de modo que o frontend tenha um único parser de streaming.
 */

function ollama_normalize_model_name(string $name): string {
    return preg_replace('/:latest$/', '', strtolower(trim($name)));
}

/**
 * Consulta um endpoint que devolve {"models": [...]} (/api/tags ou /api/ps).
 * Retorna ['ok', 'http_code', 'error', 'models'], com 'id' e 'name' preenchidos em cada modelo.
 */
function ollama_fetch_models(string $ollamaHost, string $path): array {
    $res = openai_request_with_fallback($path, $ollamaHost, '', null, 3, 8);
    $decoded = is_string($res['body']) ? json_decode($res['body'], true) : null;
    $ok = ($res['http_code'] === 200 && is_array($decoded));

    $models = [];
    if ($ok && is_array($decoded['models'] ?? null)) {
        foreach ($decoded['models'] as $m) {
            $name = $m['name'] ?? $m['model'] ?? '';
            if ($name !== '') {
                $models[] = array_merge($m, ['id' => $name, 'name' => $name]);
            }
        }
    }
    return ['ok' => $ok, 'http_code' => $res['http_code'], 'error' => $res['error'], 'models' => $models];
}

/**
 * Descarrega os demais modelos da memória e carrega o modelo escolhido.
 */
function ollama_run_model(string $ollamaHost, string $model): array {
    $unloaded = [];
    foreach (ollama_fetch_models($ollamaHost, '/api/ps')['models'] as $running) {
        if (ollama_normalize_model_name($running['name']) !== ollama_normalize_model_name($model)) {
            openai_request_with_fallback('/api/generate', $ollamaHost, '', ['model' => $running['name'], 'keep_alive' => 0], 3, 10);
            $unloaded[] = $running['name'];
        }
    }

    $res = openai_request_with_fallback('/api/generate', $ollamaHost, '', ['model' => $model, 'keep_alive' => -1], 10, 180);
    $success = ($res['http_code'] === 200);
    $error = null;
    if (!$success) {
        $decoded = is_string($res['body']) ? json_decode($res['body'], true) : null;
        $error = $decoded['error'] ?? ($res['error'] ?: "HTTP {$res['http_code']} retornado pelo Ollama");
    }
    return ['success' => $success, 'loaded' => $model, 'unloaded' => $unloaded, 'http_code' => $res['http_code'], 'error' => $error];
}

/**
 * Converte uma mensagem no formato OpenAI (content em texto ou partes multimodais)
 * para o formato nativo: content sempre em texto e imagens em base64 no campo "images".
 */
function ollama_convert_message(array $message): array {
    if (!is_array($message['content'])) {
        return $message;
    }
    $texts = [];
    $images = [];
    foreach ($message['content'] as $part) {
        if ($part['type'] === 'text') {
            $texts[] = $part['text'];
        } elseif ($part['type'] === 'image_url') {
            $images[] = preg_replace('#^data:[^,]*,#', '', $part['image_url']['url']);
        }
    }
    $converted = ['role' => $message['role'], 'content' => implode("\n\n", $texts)];
    if (!empty($images)) {
        $converted['images'] = $images;
    }
    return $converted;
}

/**
 * Monta o payload de /api/chat. $think: true/false envia o parâmetro; null omite.
 */
function ollama_build_payload(
    string $model,
    array $messages,
    ?bool $think,
    string $numGpu,
    string $numCtx,
    int $maxTokens = 0,
    ?float $temperature = null,
    ?float $topP = null,
    int $topK = 0,
    ?float $presencePenalty = null,
    ?float $frequencyPenalty = null
): array {
    $data = [
        'model' => $model,
        'messages' => array_map('ollama_convert_message', $messages),
        'stream' => true,
        'keep_alive' => '1h' // Mantém o modelo carregado entre mensagens
    ];
    $options = [];
    if ($numGpu !== '') {
        $options['num_gpu'] = (int)$numGpu;
    }
    if ($numCtx !== '') {
        $options['num_ctx'] = (int)$numCtx;
    }
    if ($maxTokens > 0) {
        $options['num_predict'] = $maxTokens;
    }
    if ($temperature !== null) {
        $options['temperature'] = $temperature;
    }
    if ($topP !== null) {
        $options['top_p'] = $topP;
    }
    if ($topK > 0) {
        $options['top_k'] = $topK;
    }
    if ($presencePenalty !== null) {
        $options['presence_penalty'] = $presencePenalty;
    }
    if ($frequencyPenalty !== null) {
        $options['frequency_penalty'] = $frequencyPenalty;
    }
    if (!empty($options)) {
        $data['options'] = $options;
    }
    if ($think !== null) {
        $data['think'] = $think;
    }
    return $data;
}

/**
 * Converte um objeto NDJSON de /api/chat em eventos no formato de streaming da OpenAI.
 * O objeto final (done: true) segue sem a mensagem, levando as durações medidas pelo Ollama.
 */
function ollama_to_stream_events(array $json): array {
    $events = [];
    $delta = [];
    if (($json['message']['thinking'] ?? '') !== '') {
        $delta['reasoning_content'] = $json['message']['thinking'];
    }
    if (($json['message']['content'] ?? '') !== '') {
        $delta['content'] = $json['message']['content'];
    }
    if (!empty($delta)) {
        $events[] = ['choices' => [['index' => 0, 'delta' => $delta]]];
    }
    if (!empty($json['done'])) {
        unset($json['message'], $json['context']);
        $events[] = $json;
    }
    return $events;
}

/**
 * Métricas gravadas no banco a partir das durações (em nanossegundos) do objeto final.
 */
function ollama_metrics(array $json): array {
    $evalCount = $json['eval_count'] ?? 0;
    $promptCount = $json['prompt_eval_count'] ?? 0;
    $evalDuration = $json['eval_duration'] ?? 0;
    $totalDuration = $json['total_duration'] ?? 0;
    return [
        'eval_count' => $evalCount,
        'prompt_eval_count' => $promptCount,
        'total_tokens' => $evalCount + $promptCount,
        'eval_duration' => $evalDuration,
        'prompt_eval_duration' => $json['prompt_eval_duration'] ?? 0,
        'load_duration' => $json['load_duration'] ?? 0,
        'total_duration' => $totalDuration,
        'total_sec' => round($totalDuration / 1e9, 2),
        'tok_per_sec' => ($evalDuration > 0) ? round($evalCount / ($evalDuration / 1e9), 1) : 0,
        'finish_reason' => (isset($json['done_reason']) && $json['done_reason'] !== '') ? (string)$json['done_reason'] : null
    ];
}
