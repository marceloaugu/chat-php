<?php
/**
 * Gerenciador de anexos do chat-php (PHP puro, sem dependências externas).
 * Suporta imagens (multimodal), arquivos de texto/código/dados e documentos (PDF, DOCX, XLSX, PPTX, ODT).
 */

define('ATTACHMENT_UPLOAD_DIR', __DIR__ . '/uploads');
define('ATTACHMENT_MAX_FILES', 5);
define('ATTACHMENT_MAX_FILE_SIZE', 10 * 1024 * 1024); // 10 MB por arquivo
define('ATTACHMENT_MAX_RAW_TEXT_BYTES', 2 * 1024 * 1024); // 2 MB lidos para extração de texto puro
define('ATTACHMENT_MAX_TEXT_CHARS_CURRENT', 60000);
define('ATTACHMENT_MAX_TEXT_CHARS_HISTORY', 12000);
define('ATTACHMENT_MAX_HISTORY_IMAGES', 3);

function attachment_image_mimes(): array {
    return [
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
    ];
}

function attachment_document_mimes(): array {
    return [
        'pdf'  => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt'  => 'application/vnd.oasis.opendocument.text',
    ];
}

function attachment_text_extensions(): array {
    return [
        'txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'jsonl', 'xml', 'yaml', 'yml',
        'log', 'ini', 'conf', 'cfg', 'sql', 'html', 'htm', 'css', 'scss',
        'js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'php', 'py', 'java',
        'c', 'h', 'cpp', 'hpp', 'cs', 'go', 'rs', 'rb', 'sh', 'bash',
        'bat', 'cmd', 'ps1', 'toml', 'env', 'diff', 'patch', 'r', 'swift', 'kt', 'lua', 'pl',
    ];
}

function attachment_format_size(int $bytes): string {
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    }
    return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
}

function attachment_lang_hint(string $ext): string {
    $map = [
        'markdown' => 'md',
        'mjs'      => 'js',
        'cjs'      => 'js',
        'htm'      => 'html',
        'yml'      => 'yaml',
        'py'       => 'python',
        'rb'       => 'ruby',
        'rs'       => 'rust',
        'cs'       => 'csharp',
        'kt'       => 'kotlin',
        'pl'       => 'perl',
        'sh'       => 'bash',
        'ps1'      => 'powershell',
        'bat'      => 'batch',
        'cmd'      => 'batch',
        'docx'     => 'text',
        'xlsx'     => 'text',
        'pptx'     => 'text',
        'odt'      => 'text',
        'pdf'      => 'text',
        'txt'      => 'text',
        'log'      => 'text',
        'csv'      => 'csv',
        'tsv'      => 'tsv',
        'jsonl'    => 'json',
        'conf'     => 'ini',
        'cfg'      => 'ini',
        'env'      => 'ini',
        'h'        => 'c',
        'hpp'      => 'cpp',
    ];
    return $map[$ext] ?? $ext;
}

/**
 * Garante a existência do diretório uploads/ com proteções contra listagem e execução de scripts.
 */
function ensure_upload_dir(): bool {
    $dir = ATTACHMENT_UPLOAD_DIR;
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
    }

    $htaccessPath = $dir . '/.htaccess';
    if (!file_exists($htaccessPath)) {
        $htaccessContent = <<<HTACCESS
Options -Indexes
<FilesMatch "\.(php|phtml|php\d|phar)$">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order allow,deny
        Deny from all
    </IfModule>
</FilesMatch>
<IfModule mod_headers.c>
    Header set X-Content-Type-Options "nosniff"
</IfModule>
HTACCESS;
        @file_put_contents($htaccessPath, $htaccessContent);
    }

    $indexPath = $dir . '/index.html';
    if (!file_exists($indexPath)) {
        @file_put_contents($indexPath, '');
    }

    return true;
}

/**
 * Converte a estrutura $_FILES['attachments'] (simples ou múltipla) em uma lista linear de arquivos.
 */
function normalize_uploaded_files(array $filesField): array {
    $normalized = [];

    if (!isset($filesField['name'])) {
        return $normalized;
    }

    if (is_array($filesField['name'])) {
        $count = count($filesField['name']);
        for ($i = 0; $i < $count; $i++) {
            $err = $filesField['error'][$i] ?? UPLOAD_ERR_NO_FILE;
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $normalized[] = [
                'name'     => (string)($filesField['name'][$i] ?? ''),
                'type'     => (string)($filesField['type'][$i] ?? ''),
                'tmp_name' => (string)($filesField['tmp_name'][$i] ?? ''),
                'error'    => (int)$err,
                'size'     => (int)($filesField['size'][$i] ?? 0),
            ];
        }
    } else {
        $err = $filesField['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err !== UPLOAD_ERR_NO_FILE) {
            $normalized[] = [
                'name'     => (string)($filesField['name'] ?? ''),
                'type'     => (string)($filesField['type'] ?? ''),
                'tmp_name' => (string)($filesField['tmp_name'] ?? ''),
                'error'    => (int)$err,
                'size'     => (int)($filesField['size'] ?? 0),
            ];
        }
    }

    return $normalized;
}

function attachment_upload_error_message(int $code, string $fileName): string {
    $safeName = $fileName !== '' ? $fileName : 'arquivo';
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return "O arquivo \"$safeName\" excede o limite de tamanho permitido pelo servidor.";
        case UPLOAD_ERR_PARTIAL:
            return "O upload de \"$safeName\" foi interrompido. Tente novamente.";
        case UPLOAD_ERR_NO_TMP_DIR:
            return "Diretório temporário de upload ausente no servidor.";
        case UPLOAD_ERR_CANT_WRITE:
            return "Falha ao gravar \"$safeName\" no disco do servidor.";
        case UPLOAD_ERR_EXTENSION:
            return "O upload de \"$safeName\" foi bloqueado por uma extensão do PHP.";
        default:
            return "Erro desconhecido ao enviar \"$safeName\".";
    }
}

function attachment_sanitize_original_name(string $name): string {
    // Normaliza separadores de diretório vindos de navegadores Windows/Unix
    $name = str_replace('\\', '/', $name);
    $name = basename($name);
    $name = preg_replace('/[\x00-\x1F\x7F]+/', '', $name);
    $name = trim((string)$name);
    if ($name === '' || $name === '.' || $name === '..') {
        $name = 'anexo';
    }
    if (mb_strlen($name, 'UTF-8') > 200) {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $base = pathinfo($name, PATHINFO_FILENAME);
        $suffix = $ext !== '' ? ('.' . $ext) : '';
        $maxBase = max(1, 200 - mb_strlen($suffix, 'UTF-8'));
        $name = mb_substr($base, 0, $maxBase, 'UTF-8') . $suffix;
    }
    return $name;
}

function attachment_detect_mime(string $path, string $fallbackMime = 'application/octet-stream'): string {
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detected = @finfo_file($finfo, $path);
            if (is_string($detected) && $detected !== '') {
                return strtolower(trim($detected));
            }
        }
    }
    return $fallbackMime;
}

/**
 * Normaliza texto para UTF-8 e aplica truncamento seguro.
 */
function normalize_utf8_text(string $text, int $maxChars): string {
    if ($text === '') {
        return '';
    }

    // Remove BOM UTF-8 se presente
    if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) {
        $text = substr($text, 3);
    }

    // Converte UTF-16LE / UTF-16BE com BOM
    if (strncmp($text, "\xFF\xFE", 2) === 0) {
        $converted = @mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE');
        if (is_string($converted)) {
            $text = $converted;
        }
    } elseif (strncmp($text, "\xFE\xFF", 2) === 0) {
        $converted = @mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE');
        if (is_string($converted)) {
            $text = $converted;
        }
    } elseif (!mb_check_encoding($text, 'UTF-8')) {
        $converted = @mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        if (is_string($converted)) {
            $text = $converted;
        }
    }

    // Remove caracteres nulos e normaliza quebras de linha
    $text = str_replace("\0", '', $text);
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = trim($text);

    if ($maxChars > 0 && mb_strlen($text, 'UTF-8') > $maxChars) {
        $text = mb_substr($text, 0, $maxChars, 'UTF-8') . "\n\n[... conteúdo truncado devido ao tamanho do arquivo ...]";
    }

    return $text;
}

function extract_text_file(string $path, int $maxChars = ATTACHMENT_MAX_TEXT_CHARS_CURRENT): string {
    if (!is_file($path) || !is_readable($path)) {
        return '';
    }
    $raw = @file_get_contents($path, false, null, 0, ATTACHMENT_MAX_RAW_TEXT_BYTES);
    if (!is_string($raw) || $raw === '') {
        return '';
    }
    return normalize_utf8_text($raw, $maxChars);
}

function attachment_load_xml_safe(string $xmlContent): ?DOMDocument {
    if ($xmlContent === '') {
        return null;
    }
    $dom = new DOMDocument();
    $prevErrors = libxml_use_internal_errors(true);
    $loaded = @$dom->loadXML($xmlContent, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prevErrors);
    return $loaded ? $dom : null;
}

function extract_docx_text(string $path, int $maxChars = ATTACHMENT_MAX_TEXT_CHARS_CURRENT): string {
    if (!class_exists('ZipArchive')) {
        return '';
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return '';
    }
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();
    if (!is_string($xml) || $xml === '') {
        return '';
    }
    $dom = attachment_load_xml_safe($xml);
    if (!$dom) {
        return '';
    }

    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
    $paragraphs = $xpath->query('//w:body//w:p');
    $lines = [];
    if ($paragraphs !== false) {
        foreach ($paragraphs as $p) {
            $buf = '';
            $nodes = $xpath->query('.//w:t | .//w:tab | .//w:br', $p);
            if ($nodes !== false) {
                foreach ($nodes as $n) {
                    if ($n->localName === 't') {
                        $buf .= $n->nodeValue;
                    } elseif ($n->localName === 'tab') {
                        $buf .= "\t";
                    } elseif ($n->localName === 'br') {
                        $buf .= "\n";
                    }
                }
            }
            $lines[] = rtrim($buf);
        }
    }

    $text = implode("\n", $lines);
    $text = preg_replace("/\n{3,}/", "\n\n", $text);
    return normalize_utf8_text((string)$text, $maxChars);
}

function extract_xlsx_text(string $path, int $maxChars = ATTACHMENT_MAX_TEXT_CHARS_CURRENT): string {
    if (!class_exists('ZipArchive')) {
        return '';
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return '';
    }

    $sharedStrings = [];
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    if (is_string($ssXml) && $ssXml !== '') {
        $ssDom = attachment_load_xml_safe($ssXml);
        if ($ssDom) {
            $xpath = new DOMXPath($ssDom);
            $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $siNodes = $xpath->query('//s:si');
            if ($siNodes !== false) {
                foreach ($siNodes as $si) {
                    $str = '';
                    $tNodes = $xpath->query('.//s:t', $si);
                    if ($tNodes !== false) {
                        foreach ($tNodes as $t) {
                            $str .= $t->nodeValue;
                        }
                    }
                    $sharedStrings[] = $str;
                }
            }
        }
    }

    $sheetEntries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entryName = $zip->getNameIndex($i);
        if (is_string($entryName) && preg_match('#^xl/worksheets/sheet(\d+)\.xml$#i', $entryName, $m)) {
            $sheetEntries[(int)$m[1]] = $entryName;
        }
    }
    ksort($sheetEntries);

    $out = [];
    $sheetIndex = 1;
    foreach ($sheetEntries as $entryName) {
        $sheetXml = $zip->getFromName($entryName);
        if (!is_string($sheetXml) || $sheetXml === '') {
            continue;
        }
        $dom = attachment_load_xml_safe($sheetXml);
        if (!$dom) {
            continue;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $rows = $xpath->query('//s:sheetData/s:row');
        $sheetLines = [];
        if ($rows !== false) {
            foreach ($rows as $row) {
                $cells = $xpath->query('s:c', $row);
                $rowVals = [];
                if ($cells !== false) {
                    foreach ($cells as $c) {
                        $type = $c->getAttribute('t');
                        $val = '';
                        if ($type === 's') {
                            $vNode = $xpath->query('s:v', $c)->item(0);
                            if ($vNode !== null) {
                                $idx = (int)$vNode->nodeValue;
                                $val = $sharedStrings[$idx] ?? '';
                            }
                        } elseif ($type === 'inlineStr') {
                            $tNodes = $xpath->query('.//s:t', $c);
                            if ($tNodes !== false) {
                                foreach ($tNodes as $t) {
                                    $val .= $t->nodeValue;
                                }
                            }
                        } else {
                            $vNode = $xpath->query('s:v', $c)->item(0);
                            if ($vNode !== null) {
                                $val = $vNode->nodeValue;
                            }
                        }
                        $val = trim(preg_replace('/\s+/', ' ', (string)$val));
                        $rowVals[] = $val;
                    }
                }
                while (!empty($rowVals) && end($rowVals) === '') {
                    array_pop($rowVals);
                }
                if (!empty($rowVals)) {
                    $sheetLines[] = implode(' | ', $rowVals);
                }
            }
        }
        if (!empty($sheetLines)) {
            $out[] = "--- Planilha {$sheetIndex} ---\n" . implode("\n", $sheetLines);
        }
        $sheetIndex++;
    }

    $zip->close();
    return normalize_utf8_text(implode("\n\n", $out), $maxChars);
}

function extract_pptx_text(string $path, int $maxChars = ATTACHMENT_MAX_TEXT_CHARS_CURRENT): string {
    if (!class_exists('ZipArchive')) {
        return '';
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return '';
    }

    $slideEntries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entryName = $zip->getNameIndex($i);
        if (is_string($entryName) && preg_match('#^ppt/slides/slide(\d+)\.xml$#i', $entryName, $m)) {
            $slideEntries[(int)$m[1]] = $entryName;
        }
    }
    ksort($slideEntries);

    $out = [];
    $slideIndex = 1;
    foreach ($slideEntries as $entryName) {
        $slideXml = $zip->getFromName($entryName);
        if (!is_string($slideXml) || $slideXml === '') {
            continue;
        }
        $dom = attachment_load_xml_safe($slideXml);
        if (!$dom) {
            continue;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $paragraphs = $xpath->query('//a:p');
        $lines = [];
        if ($paragraphs !== false) {
            foreach ($paragraphs as $p) {
                $tNodes = $xpath->query('.//a:t', $p);
                $line = '';
                if ($tNodes !== false) {
                    foreach ($tNodes as $t) {
                        $line .= $t->nodeValue;
                    }
                }
                $line = trim($line);
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
        }
        if (!empty($lines)) {
            $out[] = "--- Slide {$slideIndex} ---\n" . implode("\n", $lines);
        }
        $slideIndex++;
    }

    $zip->close();
    return normalize_utf8_text(implode("\n\n", $out), $maxChars);
}

function extract_odt_text(string $path, int $maxChars = ATTACHMENT_MAX_TEXT_CHARS_CURRENT): string {
    if (!class_exists('ZipArchive')) {
        return '';
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return '';
    }
    $xml = $zip->getFromName('content.xml');
    $zip->close();
    if (!is_string($xml) || $xml === '') {
        return '';
    }
    $dom = attachment_load_xml_safe($xml);
    if (!$dom) {
        return '';
    }

    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('text', 'urn:oasis:names:tc:opendocument:xmlns:text:1.0');
    $nodes = $xpath->query('//text:h | //text:p');
    $lines = [];
    if ($nodes !== false) {
        foreach ($nodes as $n) {
            $line = trim((string)$n->textContent);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
    }

    return normalize_utf8_text(implode("\n", $lines), $maxChars);
}

function pdf_decode_literal_string(string $raw): string {
    $len = strlen($raw);
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $ch = $raw[$i];
        if ($ch === '\\' && $i + 1 < $len) {
            $next = $raw[++$i];
            if ($next === 'n') {
                $out .= "\n";
            } elseif ($next === 'r') {
                $out .= "\r";
            } elseif ($next === 't') {
                $out .= "\t";
            } elseif ($next === 'b') {
                $out .= "\x08";
            } elseif ($next === 'f') {
                $out .= "\x0C";
            } elseif ($next === '(' || $next === ')' || $next === '\\') {
                $out .= $next;
            } elseif ($next === "\r") {
                if ($i + 1 < $len && $raw[$i + 1] === "\n") {
                    $i++;
                }
            } elseif ($next === "\n") {
                // Continuação de linha
            } elseif ($next >= '0' && $next <= '7') {
                $oct = $next;
                for ($k = 0; $k < 2 && $i + 1 < $len; $k++) {
                    $d = $raw[$i + 1];
                    if ($d >= '0' && $d <= '7') {
                        $oct .= $d;
                        $i++;
                    } else {
                        break;
                    }
                }
                $out .= chr(octdec($oct) & 0xFF);
            } else {
                $out .= $next;
            }
        } else {
            $out .= $ch;
        }
    }
    return pdf_normalize_string_encoding($out);
}

function pdf_decode_hex_string(string $hex): string {
    $clean = preg_replace('/\s+/', '', $hex);
    if (!is_string($clean) || $clean === '') {
        return '';
    }
    if ((strlen($clean) % 2) === 1) {
        $clean .= '0';
    }
    $bin = @hex2bin($clean);
    if (!is_string($bin)) {
        return '';
    }
    return pdf_normalize_string_encoding($bin);
}

function pdf_normalize_string_encoding(string $str): string {
    if (strncmp($str, "\xFE\xFF", 2) === 0) {
        $converted = @mb_convert_encoding(substr($str, 2), 'UTF-8', 'UTF-16BE');
        return is_string($converted) ? $converted : '';
    }
    if (!mb_check_encoding($str, 'UTF-8')) {
        $converted = @mb_convert_encoding($str, 'UTF-8', 'Windows-1252');
        return is_string($converted) ? $converted : $str;
    }
    return $str;
}

/**
 * Extrai strings de operadores Tj, ', " e TJ dentro de um bloco BT ... ET de PDF.
 */
function pdf_parse_text_block(string $block): string {
    $len = strlen($block);
    $i = 0;
    $out = '';
    $tokens = [];

    while ($i < $len) {
        $ch = $block[$i];
        if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n" || $ch === "\f") {
            $i++;
            continue;
        }
        if ($ch === '%') {
            while ($i < $len && $block[$i] !== "\n" && $block[$i] !== "\r") {
                $i++;
            }
            continue;
        }
        if ($ch === '(') {
            $i++;
            $depth = 1;
            $str = '';
            while ($i < $len && $depth > 0) {
                $c = $block[$i];
                if ($c === '\\' && $i + 1 < $len) {
                    $str .= $c . $block[$i + 1];
                    $i += 2;
                    continue;
                }
                if ($c === '(') {
                    $depth++;
                } elseif ($c === ')') {
                    $depth--;
                    if ($depth === 0) {
                        $i++;
                        break;
                    }
                }
                $str .= $c;
                $i++;
            }
            $tokens[] = ['type' => 'str', 'value' => pdf_decode_literal_string($str)];
            continue;
        }
        if ($ch === '<') {
            if ($i + 1 < $len && $block[$i + 1] === '<') {
                $i += 2;
                continue;
            }
            $end = strpos($block, '>', $i + 1);
            if ($end === false) {
                break;
            }
            $hex = substr($block, $i + 1, $end - $i - 1);
            $tokens[] = ['type' => 'str', 'value' => pdf_decode_hex_string($hex)];
            $i = $end + 1;
            continue;
        }
        if ($ch === '[') {
            $i++;
            $arr = [];
            while ($i < $len && $block[$i] !== ']') {
                $c = $block[$i];
                if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n") {
                    $i++;
                    continue;
                }
                if ($c === '(') {
                    $i++;
                    $depth = 1;
                    $str = '';
                    while ($i < $len && $depth > 0) {
                        $cc = $block[$i];
                        if ($cc === '\\' && $i + 1 < $len) {
                            $str .= $cc . $block[$i + 1];
                            $i += 2;
                            continue;
                        }
                        if ($cc === '(') {
                            $depth++;
                        } elseif ($cc === ')') {
                            $depth--;
                            if ($depth === 0) {
                                $i++;
                                break;
                            }
                        }
                        $str .= $cc;
                        $i++;
                    }
                    $arr[] = ['type' => 'str', 'value' => pdf_decode_literal_string($str)];
                    continue;
                }
                if ($c === '<') {
                    $end = strpos($block, '>', $i + 1);
                    if ($end === false) {
                        break;
                    }
                    $hex = substr($block, $i + 1, $end - $i - 1);
                    $arr[] = ['type' => 'str', 'value' => pdf_decode_hex_string($hex)];
                    $i = $end + 1;
                    continue;
                }
                // Número de ajuste de kerning
                $start = $i;
                while ($i < $len && strpos("0123456789.-+", $block[$i]) !== false) {
                    $i++;
                }
                if ($i > $start) {
                    $arr[] = ['type' => 'num', 'value' => (float)substr($block, $start, $i - $start)];
                } else {
                    $i++;
                }
            }
            if ($i < $len && $block[$i] === ']') {
                $i++;
            }
            $tokens[] = ['type' => 'arr', 'value' => $arr];
            continue;
        }
        // Operador ou palavra-chave
        $start = $i;
        while ($i < $len && strpos(" \t\r\n\f()<>[]{}/%", $block[$i]) === false) {
            $i++;
        }
        if ($i === $start) {
            $i++;
            continue;
        }
        $op = substr($block, $start, $i - $start);
        if ($op === 'Tj' || $op === "'" || $op === '"') {
            $last = end($tokens);
            if (is_array($last) && $last['type'] === 'str') {
                if ($op === "'" || $op === '"') {
                    $out .= "\n";
                }
                $out .= $last['value'];
            }
            $tokens = [];
        } elseif ($op === 'TJ') {
            $last = end($tokens);
            if (is_array($last) && $last['type'] === 'arr') {
                foreach ($last['value'] as $item) {
                    if ($item['type'] === 'str') {
                        $out .= $item['value'];
                    } elseif ($item['type'] === 'num' && $item['value'] < -150) {
                        $out .= ' ';
                    }
                }
            }
            $tokens = [];
        } elseif ($op === 'T*' || $op === 'TD' || $op === 'Td' || $op === 'Tm') {
            if ($out !== '' && substr($out, -1) !== "\n") {
                $out .= "\n";
            }
            $tokens = [];
        }
    }

    return $out;
}

function extract_pdf_text(string $path, int $maxChars = ATTACHMENT_MAX_TEXT_CHARS_CURRENT): string {
    if (!is_file($path) || !is_readable($path)) {
        return '';
    }
    $content = @file_get_contents($path);
    if (!is_string($content) || $content === '') {
        return '';
    }

    $parts = [];
    if (preg_match_all('/(<<[^>]*>>\s*)?stream(?:\r\n|\n|\r)(.*?)(?:\r\n|\n|\r)?endstream/s', $content, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $header = $m[1] ?? '';
            $rawStream = $m[2] ?? '';

            // Ignora streams de imagem binários
            if (preg_match('#/(DCTDecode|JPXDecode|JBIG2Decode|CCITTFaxDecode)\b#i', $header)) {
                continue;
            }

            $decoded = $rawStream;
            if (stripos($header, '/FlateDecode') !== false || ($header === '' && strlen($rawStream) > 2)) {
                $uncomp = @gzuncompress($rawStream);
                if ($uncomp === false) {
                    $uncomp = @gzinflate($rawStream);
                }
                if ($uncomp === false) {
                    $trimmed = ltrim($rawStream, "\r\n");
                    $uncomp = @gzuncompress($trimmed);
                }
                if (is_string($uncomp)) {
                    $decoded = $uncomp;
                } elseif (stripos($header, '/FlateDecode') !== false) {
                    continue;
                }
            }

            if (strpos($decoded, 'BT') === false || strpos($decoded, 'ET') === false) {
                continue;
            }

            if (preg_match_all('/\bBT\b(.*?)\bET\b/s', $decoded, $btMatches)) {
                foreach ($btMatches[1] as $btBlock) {
                    $extracted = trim(pdf_parse_text_block($btBlock));
                    if ($extracted !== '') {
                        $parts[] = $extracted;
                    }
                }
            }
        }
    }

    $text = trim(implode("\n", $parts));
    if ($text !== '') {
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return normalize_utf8_text((string)$text, $maxChars);
    }

    // Fallback opcional para utilitário pdftotext se disponível no sistema
    if (function_exists('shell_exec')) {
        $isWindows = stripos(PHP_OS_FAMILY, 'Windows') !== false;
        $whichCmd = $isWindows ? 'where pdftotext 2>NUL' : 'command -v pdftotext 2>/dev/null';
        $pdftotextBin = trim((string)@shell_exec($whichCmd));
        if ($pdftotextBin !== '') {
            $firstBin = trim(explode("\n", $pdftotextBin)[0]);
            if ($firstBin !== '') {
                $cmd = escapeshellarg($firstBin) . ' -enc UTF-8 ' . escapeshellarg($path) . ' -';
                $shellOut = @shell_exec($cmd);
                if (is_string($shellOut) && trim($shellOut) !== '') {
                    return normalize_utf8_text($shellOut, $maxChars);
                }
            }
        }
    }

    return '';
}

function extract_image_ocr_text(string $path, int $maxChars = ATTACHMENT_MAX_TEXT_CHARS_CURRENT): string {
    if (!is_file($path) || !is_readable($path) || !function_exists('shell_exec')) {
        return '';
    }

    $isWindows = stripos(PHP_OS_FAMILY, 'Windows') !== false;
    $whichCmd = $isWindows ? 'where tesseract 2>NUL' : 'command -v tesseract 2>/dev/null';
    $tesseractBin = trim((string)@shell_exec($whichCmd));
    if ($tesseractBin === '') {
        return '';
    }

    $firstBin = trim(explode("\n", $tesseractBin)[0]);
    if ($firstBin === '') {
        return '';
    }

    $nullDev = $isWindows ? 'NUL' : '/dev/null';
    $cmdWithLangs = escapeshellarg($firstBin) . ' ' . escapeshellarg($path) . ' stdout -l por+eng --psm 3 2>' . $nullDev;
    $shellOut = @shell_exec($cmdWithLangs);
    if (!is_string($shellOut) || trim($shellOut) === '') {
        $cmdDefault = escapeshellarg($firstBin) . ' ' . escapeshellarg($path) . ' stdout --psm 3 2>' . $nullDev;
        $shellOut = @shell_exec($cmdDefault);
    }

    if (is_string($shellOut) && trim($shellOut) !== '') {
        return normalize_utf8_text($shellOut, $maxChars);
    }

    return '';
}

function extract_attachment_text(string $path, string $ext, string $attachmentType, int $maxChars = ATTACHMENT_MAX_TEXT_CHARS_CURRENT): string {
    if ($attachmentType === 'text') {
        return extract_text_file($path, $maxChars);
    }
    if ($attachmentType === 'document') {
        switch ($ext) {
            case 'pdf':
                return extract_pdf_text($path, $maxChars);
            case 'docx':
                return extract_docx_text($path, $maxChars);
            case 'xlsx':
                return extract_xlsx_text($path, $maxChars);
            case 'pptx':
                return extract_pptx_text($path, $maxChars);
            case 'odt':
                return extract_odt_text($path, $maxChars);
        }
    }
    return '';
}

/**
 * Valida todos os arquivos enviados antes de gravar qualquer um no disco.
 * Retorna ['ok' => true, 'attachments' => [...]] ou ['ok' => false, 'error' => '...'].
 */
function validate_and_store_attachments(array $filesField): array {
    $files = normalize_uploaded_files($filesField);
    if (empty($files)) {
        return ['ok' => true, 'attachments' => []];
    }

    if (count($files) > ATTACHMENT_MAX_FILES) {
        return [
            'ok' => false,
            'error' => 'Limite excedido: você pode anexar no máximo ' . ATTACHMENT_MAX_FILES . ' arquivos por mensagem.'
        ];
    }

    $imageMimes = attachment_image_mimes();
    $docMimes = attachment_document_mimes();
    $textExts = attachment_text_extensions();

    // 1. Fase de validação completa (sem gravações parciais)
    $validated = [];
    foreach ($files as $file) {
        $originalName = attachment_sanitize_original_name($file['name']);

        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => attachment_upload_error_message($file['error'], $originalName)];
        }

        if ($file['size'] <= 0 || !is_file($file['tmp_name'])) {
            return ['ok' => false, 'error' => "O arquivo \"$originalName\" está vazio ou inválido."];
        }

        if ($file['size'] > ATTACHMENT_MAX_FILE_SIZE) {
            $maxLabel = attachment_format_size(ATTACHMENT_MAX_FILE_SIZE);
            return ['ok' => false, 'error' => "O arquivo \"$originalName\" excede o limite de {$maxLabel}."];
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === 'svg') {
            return ['ok' => false, 'error' => "Arquivos SVG não são permitidos por segurança (\"$originalName\")."];
        }

        $attachmentType = null;
        $mimeType = 'application/octet-stream';

        if (isset($imageMimes[$ext])) {
            $detectedMime = attachment_detect_mime($file['tmp_name'], $imageMimes[$ext]);
            $imgInfo = @getimagesize($file['tmp_name']);
            if ($imgInfo === false || !in_array($detectedMime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
                return ['ok' => false, 'error' => "O arquivo \"$originalName\" não é uma imagem válida (PNG, JPG, WEBP ou GIF)."];
            }
            $attachmentType = 'image';
            $mimeType = $detectedMime;
        } elseif (isset($docMimes[$ext])) {
            $attachmentType = 'document';
            $mimeType = $docMimes[$ext];
        } elseif (in_array($ext, $textExts, true)) {
            $attachmentType = 'text';
            $detectedMime = attachment_detect_mime($file['tmp_name'], 'text/plain');
            if ($detectedMime === 'application/octet-stream' || $detectedMime === '') {
                $mimeType = 'text/plain';
            } else {
                $mimeType = $detectedMime;
            }
        } else {
            return [
                'ok' => false,
                'error' => "Tipo de arquivo não suportado: \"$originalName\". Permitidos: imagens (PNG, JPG, WEBP, GIF), documentos (PDF, DOCX, XLSX, PPTX, ODT) e arquivos de texto/código."
            ];
        }

        $validated[] = [
            'tmp_name'        => $file['tmp_name'],
            'original_name'   => $originalName,
            'ext'             => $ext,
            'mime_type'       => $mimeType,
            'file_size'       => (int)$file['size'],
            'attachment_type' => $attachmentType,
        ];
    }

    // 2. Garante diretório seguro
    if (!ensure_upload_dir()) {
        return ['ok' => false, 'error' => 'Não foi possível criar ou acessar o diretório de uploads no servidor.'];
    }

    // 3. Fase de gravação + extração de texto (com rollback em caso de falha)
    $stored = [];
    $storedFilesOnDisk = [];

    foreach ($validated as $item) {
        $storedName = date('Ymd_His') . '_' . bin2hex(random_bytes(12)) . '.' . $item['ext'];
        $destPath = ATTACHMENT_UPLOAD_DIR . '/' . $storedName;

        $moved = false;
        if (is_uploaded_file($item['tmp_name'])) {
            $moved = @move_uploaded_file($item['tmp_name'], $destPath);
        } elseif (PHP_SAPI === 'cli') {
            $moved = @copy($item['tmp_name'], $destPath);
        }

        if (!$moved) {
            delete_attachment_files($storedFilesOnDisk);
            return ['ok' => false, 'error' => 'Falha ao salvar o arquivo "' . $item['original_name'] . '" no servidor.'];
        }

        $storedFilesOnDisk[] = $storedName;
        $extractedText = null;
        if ($item['attachment_type'] === 'text' || $item['attachment_type'] === 'document') {
            $extracted = extract_attachment_text($destPath, $item['ext'], $item['attachment_type'], ATTACHMENT_MAX_TEXT_CHARS_CURRENT);
            $extractedText = $extracted !== '' ? $extracted : null;
        }

        $stored[] = [
            'original_name'   => $item['original_name'],
            'stored_name'     => $storedName,
            'mime_type'       => $item['mime_type'],
            'file_size'       => $item['file_size'],
            'attachment_type' => $item['attachment_type'],
            'extracted_text'  => $extractedText,
        ];
    }

    return ['ok' => true, 'attachments' => $stored];
}

/**
 * Remove com segurança uma lista de arquivos armazenados em uploads/.
 */
function delete_attachment_files(array $storedNames): void {
    foreach ($storedNames as $name) {
        if (!is_string($name) || $name === '') {
            continue;
        }
        $safe = basename($name);
        $path = ATTACHMENT_UPLOAD_DIR . '/' . $safe;
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

/**
 * Formata metadados de um anexo para resposta JSON ao frontend (sem expor caminhos internos).
 */
function format_attachment_for_client(array $row): array {
    $id = (int)($row['id'] ?? 0);
    return [
        'id'              => $id,
        'original_name'   => (string)($row['original_name'] ?? 'anexo'),
        'mime_type'       => (string)($row['mime_type'] ?? 'application/octet-stream'),
        'file_size'       => (int)($row['file_size'] ?? 0),
        'attachment_type' => (string)($row['attachment_type'] ?? 'other'),
        'url'             => 'api.php?action=get_attachment&id=' . $id,
    ];
}

/**
 * Monta o campo `content` da mensagem de usuário para /v1/chat/completions.
 * Retorna string simples quando não há partes multimodais (máxima compatibilidade com modelos só-texto)
 * ou array multimodal quando há imagens/arquivos nativos.
 */
function build_openai_user_content(
    string $userText,
    array $attachments,
    bool $isCurrentTurn,
    string $openaiBaseUrl,
    int &$remainingImageBudget,
    bool $allowImageParts = true
) {
    $textParts = [];
    $mediaParts = [];

    if (trim($userText) !== '') {
        $textParts[] = trim($userText);
    }

    $maxChars = $isCurrentTurn ? ATTACHMENT_MAX_TEXT_CHARS_CURRENT : ATTACHMENT_MAX_TEXT_CHARS_HISTORY;
    $isOfficialOpenAI = (stripos($openaiBaseUrl, 'api.openai.com') !== false);

    foreach ($attachments as $att) {
        $name = (string)($att['original_name'] ?? 'anexo');
        $mime = (string)($att['mime_type'] ?? 'application/octet-stream');
        $size = attachment_format_size((int)($att['file_size'] ?? 0));
        $type = (string)($att['attachment_type'] ?? 'other');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $storedName = (string)($att['stored_name'] ?? '');
        $filePath = $storedName !== '' ? (ATTACHMENT_UPLOAD_DIR . '/' . basename($storedName)) : '';

        if ($type === 'image') {
            if (!$allowImageParts) {
                $ocrText = (string)($att['extracted_text'] ?? '');
                if ($ocrText === '' && $isCurrentTurn && $filePath !== '' && is_file($filePath) && is_readable($filePath)) {
                    $ocrText = extract_image_ocr_text($filePath, $maxChars);
                }
                if ($ocrText !== '') {
                    if (mb_strlen($ocrText, 'UTF-8') > $maxChars) {
                        $ocrText = mb_substr($ocrText, 0, $maxChars, 'UTF-8') . "\n\n[... conteúdo truncado devido ao tamanho do arquivo ...]";
                    }
                    $textParts[] = "[Imagem anexada: {$name} ({$size}) — texto extraído via OCR]\n```text\n{$ocrText}\n```";
                } else {
                    $textParts[] = "[Imagem anexada: {$name} ({$size}) — o servidor HTTP atual (Pantheon) aceita apenas texto e não foi possível extrair texto da imagem via OCR.]";
                }
                continue;
            }
            if ($remainingImageBudget > 0 && $filePath !== '' && is_file($filePath) && is_readable($filePath)) {
                $bin = @file_get_contents($filePath);
                if (is_string($bin) && $bin !== '') {
                    $b64 = base64_encode($bin);
                    $mediaParts[] = [
                        'type' => 'image_url',
                        'image_url' => [
                            'url' => "data:{$mime};base64,{$b64}"
                        ]
                    ];
                    $remainingImageBudget--;
                }
            } else {
                $textParts[] = "[Imagem anexada: {$name} ({$size})]";
            }
            continue;
        }

        $extracted = (string)($att['extracted_text'] ?? '');
        if ($extracted === '' && $filePath !== '' && is_file($filePath) && is_readable($filePath)) {
            $extracted = extract_attachment_text($filePath, $ext, $type, $maxChars);
        }

        if ($extracted !== '') {
            if (mb_strlen($extracted, 'UTF-8') > $maxChars) {
                $extracted = mb_substr($extracted, 0, $maxChars, 'UTF-8') . "\n\n[... conteúdo truncado devido ao tamanho do arquivo ...]";
            }
            $langHint = attachment_lang_hint($ext);
            $textParts[] = "[Arquivo anexado: {$name} ({$mime}, {$size})]\n```{$langHint}\n{$extracted}\n```";
        } elseif ($ext === 'pdf' && $isOfficialOpenAI && $isCurrentTurn && $filePath !== '' && is_file($filePath) && is_readable($filePath)) {
            $bin = @file_get_contents($filePath);
            if (is_string($bin) && $bin !== '') {
                $mediaParts[] = [
                    'type' => 'file',
                    'file' => [
                        'filename' => $name,
                        'file_data' => 'data:application/pdf;base64,' . base64_encode($bin)
                    ]
                ];
            } else {
                $textParts[] = "[Arquivo anexado: {$name} — não foi possível extrair texto automaticamente (possível PDF escaneado ou protegido).]";
            }
        } else {
            $textParts[] = "[Arquivo anexado: {$name} — não foi possível extrair texto automaticamente (possível PDF escaneado ou protegido).]";
        }
    }

    $combinedText = implode("\n\n", $textParts);

    if (empty($mediaParts)) {
        return $combinedText !== '' ? $combinedText : 'Analise o(s) arquivo(s) anexado(s).';
    }

    $contentArray = [
        [
            'type' => 'text',
            'text' => $combinedText !== '' ? $combinedText : 'Analise o(s) arquivo(s) anexado(s).'
        ]
    ];
    foreach ($mediaParts as $mp) {
        $contentArray[] = $mp;
    }

    return $contentArray;
}
