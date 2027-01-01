<?php
if (PHP_SAPI === 'cli') return;
if (!isset($_SERVER['REQUEST_URI'])) return;
$uri = $_SERVER['REQUEST_URI'];
if (preg_match('#/(admin|popup/)#', $uri)) return;
if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') return;

ob_start(function ($buffer) {
    $ct = '';
    foreach (headers_list() as $h) {
        if (stripos($h, 'Content-Type:') === 0) {
            $ct = trim(substr($h, 13));
            break;
        }
    }
    if (strpos($ct, 'text/html') === false && strpos($ct, 'text/plain') === false) {
        return $buffer;
    }
    $isGzip = strlen($buffer) > 2 && ord($buffer[0]) === 0x1f && ord($buffer[1]) === 0x8b;
    if ($isGzip) {
        $buffer = gzdecode($buffer);
        if ($buffer === false) return false;
    }
    // Real pages only: job, AJAX and API replies ("OK") are text/html too and must stay intact.
    $pos = strripos($buffer, '</body>');
    if ($pos === false) {
        return $isGzip ? false : $buffer;
    }
    // Версия в URL должна строиться по времени изменения самого скрипта.
    // При filemtime(__FILE__) любая правка JS оставляла бы URL прежним, и
    // браузер продолжал бы отдавать старую версию из своего кэша: у Apache
    // для этого файла нет Cache-Control, только Last-Modified + ETag.
    $jsFile = __DIR__ . '/../../templates/piper_tts/js/piper_tts.js';
    $jsVer = is_file($jsFile) ? (string)filemtime($jsFile) : (string)filemtime(__FILE__);
    $wsJs = '';
    // The core has defined the port by the time the page is sent.
    if (defined('WEBSOCKETS_PORT') && (int)WEBSOCKETS_PORT > 0) {
        $wsJs = 'window.PIPER_WS_PORT=window.PIPER_WS_PORT||' . (int)WEBSOCKETS_PORT . ';';
    }
    $wsUrl = trim((string)@file_get_contents(__DIR__ . '/../../cms/piper_tts/ws_url.txt'));
    if ($wsUrl !== '' && preg_match('#^wss?://[^\s]+$#i', $wsUrl)) {
        $wsJs .= 'window.PIPER_WS_URL=window.PIPER_WS_URL||' . json_encode($wsUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';';
    }
    $root = defined('ROOTHTML') ? trim((string)ROOTHTML, '/') : '';
    $jsUrl = ($root !== '' ? '/' . $root : '') . '/templates/piper_tts/js/piper_tts.js?' . $jsVer;
    $script = '<script>' . $wsJs . 'if(window.top===window.self){var s=document.createElement("script");s.src=' . json_encode($jsUrl, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) . ';document.body.appendChild(s)}</script>';
    $buffer = substr_replace($buffer, $script . "\n</body>", $pos, 7);
    if ($isGzip) {
        $buffer = gzencode($buffer);
    }
    return $buffer;
});
