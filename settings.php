<?php
/**
 * Configuração da aplicação: carrega o .env e define qual tipo de API será usado (API_TYPE).
 * Não abre conexão com o banco, por isso pode ser incluído também pelo index.php.
 */

// Carrega variáveis do arquivo .env se existir (sem dependência externa)
if (file_exists(__DIR__ . '/.env')) {
    $env_lines = file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($env_lines as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            list($key, $val) = explode('=', $line, 2);
            $key = trim($key);
            $val = trim($val, " \t\n\r\0\x0B\"'");
            putenv("$key=$val");
            $_ENV[$key] = $val;
            $_SERVER[$key] = $val;
        }
    }
}

// Tipo de API: 'openai' (padrão /v1, também aceito por vLLM, llama.cpp, LM Studio etc.) ou 'ollama' (API nativa)
$api_type = strtolower(trim((string)($_ENV['API_TYPE'] ?? getenv('API_TYPE') ?: 'openai')));
if ($api_type === '') {
    $api_type = 'openai';
}
$api_config_error = null;
if (!in_array($api_type, ['openai', 'ollama'], true)) {
    $api_config_error = "API_TYPE inválido: \"$api_type\". Use \"openai\" ou \"ollama\".";
}

// Segundos sem receber nenhum dado do modelo antes de desistir. Não limita a duração total da resposta.
// Arquivos longos podem levar vários minutos até o primeiro token, principalmente sem GPU.
$api_timeout = (int)($_ENV['API_TIMEOUT'] ?? getenv('API_TIMEOUT') ?: 0);
if ($api_timeout <= 0) {
    $api_timeout = 900;
}

// Opcional: máximo de tokens de resposta (0 = não envia o parâmetro e o servidor decide).
$api_max_tokens = (int)($_ENV['API_MAX_TOKENS'] ?? getenv('API_MAX_TOKENS') ?: 0);
if ($api_max_tokens < 0) {
    $api_max_tokens = 0;
}

// Opcional (Pantheon): limite de tokens no bloco <think> antes de forçar </think> (0 = padrão do modelo).
$api_reasoning_budget = (int)($_ENV['API_REASONING_BUDGET'] ?? getenv('API_REASONING_BUDGET') ?: 0);
if ($api_reasoning_budget < 0) {
    $api_reasoning_budget = 0;
}

// Configurações da API OpenAI (ou endpoint compatível padrão /v1) — usadas quando API_TYPE=openai
$openai_api_key = $_ENV['OPENAI_API_KEY'] ?? getenv('OPENAI_API_KEY') ?: 'ollama';
$openai_base_url = $_ENV['OPENAI_BASE_URL'] ?? getenv('OPENAI_BASE_URL') ?: 'http://127.0.0.1:11434/v1';
$openai_base_url = rtrim($openai_base_url, '/');
if (!preg_match('#/v\d+$#i', $openai_base_url)) {
    $openai_base_url .= '/v1';
}

// Configurações da API nativa do Ollama — usadas quando API_TYPE=ollama
$ollama_host = trim((string)($_ENV['OLLAMA_HOST'] ?? getenv('OLLAMA_HOST') ?: ''));
if ($ollama_host === '') {
    $ollama_host = 'http://127.0.0.1:11434';
}
// O próprio Ollama usa OLLAMA_HOST sem esquema e com 0.0.0.0 (ex.: "0.0.0.0:11434"); converte para uma URL acessível
if (!preg_match('#^https?://#i', $ollama_host)) {
    $ollama_host = 'http://' . $ollama_host;
    if (!preg_match('#:\d+/*$#', $ollama_host)) {
        $ollama_host = rtrim($ollama_host, '/') . ':11434';
    }
}
$ollama_host = str_replace('//0.0.0.0', '//127.0.0.1', rtrim($ollama_host, '/'));
// Remove sufixos /api ou /v1 incluídos por engano
$ollama_host = preg_replace('#/(api|v1)$#i', '', $ollama_host);

// Opcionais: camadas na GPU e tamanho do contexto. Vazios = o Ollama decide.
$ollama_num_gpu = trim((string)($_ENV['OLLAMA_NUM_GPU'] ?? getenv('OLLAMA_NUM_GPU')));
$ollama_num_ctx = trim((string)($_ENV['OLLAMA_NUM_CTX'] ?? getenv('OLLAMA_NUM_CTX')));
