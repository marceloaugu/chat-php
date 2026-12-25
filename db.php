<?php
require_once __DIR__ . '/settings.php';

if ($api_config_error !== null) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $api_config_error], JSON_UNESCAPED_UNICODE);
    exit;
}

// Configurações do Banco de Dados
$host = $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost';
$db   = $_ENV['DB_NAME'] ?? getenv('DB_NAME') ?: 'chat_app';
$user = $_ENV['DB_USER'] ?? getenv('DB_USER') ?: 'ubuntu';
$pass = $_ENV['DB_PASS'] ?? getenv('DB_PASS') ?: '';
if ($pass === false || $pass === null) {
    $pass = '';
}
$charset = 'utf8mb4';

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

function connect_and_setup_db($host, $db, $user, $pass, $charset, $options) {
    // Tenta se conectar diretamente ao banco primeiro
    try {
        $dsn = "mysql:host=$host;dbname=$db;charset=$charset";
        $pdo = new PDO($dsn, $user, $pass, $options);
    } catch (\PDOException $e) {
        if ($e->getCode() == 1045) {
            throw $e;
        }
        // Se falhar (ex: banco de dados ainda não existe), tenta o setup automático
        $dsn_setup = "mysql:host=$host;charset=$charset";
        $pdo = new PDO($dsn_setup, $user, $pass, $options);

        // Cria banco de dados se não existir
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET $charset COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `$db`");
    }

    // Cria tabela conversations se não existir
    $pdo->exec("CREATE TABLE IF NOT EXISTS conversations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) DEFAULT 'Nova Conversa',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    // Cria tabela messages se não existir
    $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        conversation_id INT,
        role ENUM('user', 'assistant') NOT NULL,
        model VARCHAR(100) DEFAULT NULL,
        content MEDIUMTEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    // Garante que a coluna 'model' existe na tabela 'messages'
    $stmt = $pdo->query("SHOW COLUMNS FROM messages LIKE 'model'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE messages ADD COLUMN model VARCHAR(100) DEFAULT NULL AFTER role");
    }

    // Garante que a coluna 'metrics' existe na tabela 'messages'
    $stmt_m = $pdo->query("SHOW COLUMNS FROM messages LIKE 'metrics'");
    if (!$stmt_m->fetch()) {
        $pdo->exec("ALTER TABLE messages ADD COLUMN metrics TEXT DEFAULT NULL AFTER content");
    }

    // Garante utf8mb4 e MEDIUMTEXT em bancos já existentes, preservando collation utf8mb4 atual (ex.: utf8mb4_general_ci)
    try {
        $stmtContentCol = $pdo->query("SHOW FULL COLUMNS FROM messages LIKE 'content'");
        $contentCol = $stmtContentCol ? $stmtContentCol->fetch() : null;
        if ($contentCol) {
            $colType = strtolower((string)($contentCol['Type'] ?? ''));
            $colCollation = (string)($contentCol['Collation'] ?? '');
            $isUtf8mb4 = (stripos($colCollation, 'utf8mb4_') === 0);
            if ($colType === 'text' || !$isUtf8mb4) {
                $targetCollation = ($isUtf8mb4 && preg_match('/^[a-z0-9_]+$/i', $colCollation))
                    ? $colCollation
                    : 'utf8mb4_unicode_ci';
                $pdo->exec("ALTER TABLE messages MODIFY COLUMN content MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE $targetCollation NOT NULL");
            }
        }

        $stmtTitleCol = $pdo->query("SHOW FULL COLUMNS FROM conversations LIKE 'title'");
        $titleCol = $stmtTitleCol ? $stmtTitleCol->fetch() : null;
        if ($titleCol) {
            $titleCollation = (string)($titleCol['Collation'] ?? '');
            if (stripos($titleCollation, 'utf8mb4_') !== 0) {
                $pdo->exec("ALTER TABLE conversations CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            }
        }
    } catch (\PDOException $e) {
        // Ignora caso o usuário do banco não tenha permissão de ALTER
    }

    // Cria tabela message_attachments se não existir
    $pdo->exec("CREATE TABLE IF NOT EXISTS message_attachments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        message_id INT NOT NULL,
        conversation_id INT NOT NULL,
        original_name VARCHAR(255) NOT NULL,
        stored_name VARCHAR(255) NOT NULL,
        mime_type VARCHAR(120) NOT NULL,
        file_size INT UNSIGNED NOT NULL DEFAULT 0,
        attachment_type ENUM('image', 'text', 'document', 'other') NOT NULL DEFAULT 'other',
        extracted_text MEDIUMTEXT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_message_id (message_id),
        INDEX idx_conversation_id (conversation_id),
        FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
        FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    return $pdo;
}

$pdo = null;
$db_error = null;

try {
    $pdo = connect_and_setup_db($host, $db, $user, $pass, $charset, $options);
} catch (\PDOException $e) {
    // Fallback automático para ambiente local XAMPP (root sem senha) caso o usuário do .env não exista localmente
    if ($e->getCode() == 1045 && $user !== 'root' && ($host === 'localhost' || $host === '127.0.0.1')) {
        try {
            $pdo = connect_and_setup_db($host, $db, 'root', '', $charset, $options);
        } catch (\PDOException $e2) {
            $db_error = $e2->getMessage();
        }
    } else {
        $db_error = $e->getMessage();
    }

    if (!$pdo && !defined('API_ALLOW_NO_DB')) {
        die("Erro ao conectar ou configurar o banco de dados: " . $db_error);
    }
}
?>