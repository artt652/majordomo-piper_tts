<?php
/**
 * Piper engine installer: the prebuilt engine from artt652/piper-engine
 * (native/sources.tsv, sha256-checked) plus the default voice. No root,
 * Python or shell tools needed. Run by the module in the background
 * (--job=FILE) or by hand:
 *
 *     php modules/piper_tts/bin/install.php
 *
 * The last log line is "[PiperSetup] Done" or "[PiperSetup] FAILED: ...".
 */
if (PHP_SAPI !== 'cli') {
    header('HTTP/1.0 403 Forbidden');
    exit;
}

require_once dirname(dirname(__FILE__)) . '/lib/engine.php';

$opt = getopt('', array('job:', 'base:', 'models-dir:', 'voice:', 'help'));
if (isset($opt['help'])) {
    echo "php install.php [--job=FILE] [--base=DIR] [--models-dir=DIR] [--voice=NAME]\n";
    echo "  --job        job file (JSON) written by the module\n";
    echo "  --base       engine dir, default: <site>/cms/piper_tts\n";
    echo "  --models-dir voices dir, default: <base>/voices\n";
    echo "  --voice      default voice, default: irina-medium\n";
    exit(0);
}

$base = isset($opt['base']) ? $opt['base'] : PiperEngine::baseDir();
$modelsDir = isset($opt['models-dir']) ? $opt['models-dir'] : '';
$voice = isset($opt['voice']) ? $opt['voice'] : 'irina-medium';
$logFile = null;

if (isset($opt['job'])) {
    $job = @json_decode((string)@file_get_contents($opt['job']), true);
    if (!is_array($job)) {
        fwrite(STDERR, "bad job file: {$opt['job']}\n");
        exit(2);
    }
    if (!empty($job['base'])) $base = $job['base'];
    if (!empty($job['models_dir'])) $modelsDir = $job['models_dir'];
    if (!empty($job['voice'])) $voice = $job['voice'];
    if (!empty($job['log'])) $logFile = $job['log'];
}
$base = PiperEngine::trimDir($base);
$modelsDir = $modelsDir !== '' ? PiperEngine::trimDir($modelsDir) : $base . '/voices';
if ($logFile === null) {
    $logFile = sys_get_temp_dir() . '/piper_tts_install_' . date('Ymd_His') . '.log';
}

$LOG = @fopen($logFile, 'a');
if ($LOG === false) {
    fwrite(STDERR, "cannot open log: $logFile\n");
    exit(2);
}

function piperSay($msg)
{
    global $LOG;
    $line = '[PiperSetup] ' . $msg . "\n";
    @fwrite($LOG, $line);
    @fflush($LOG);
    echo $line;
}

try {
    piperSay('start ' . date('Y-m-d H:i:s'));
    piperSay('platform=' . PiperEngine::platform() . ' php=' . PHP_VERSION . ' base=' . $base);

    PiperEngine::install($base, 'piperSay');

    // The voice is optional: the engine already works, voices can be added on the Models tab.
    $vParts = explode('-', $voice, 2);
    $vName = $vParts[0];
    $vQuality = (isset($vParts[1]) && $vParts[1] !== '') ? $vParts[1] : 'medium';
    $vBase = 'ru_RU-' . $vName . '-' . $vQuality;
    $voiceDir = $modelsDir . '/' . $vBase;
    piperSay('голос по умолчанию: ' . $vBase . ' → ' . $voiceDir);
    if (!is_dir($voiceDir)) @mkdir($voiceDir, 0755, true);
    if (!is_dir($voiceDir) || !is_writable($voiceDir)) {
        piperSay('  каталог ' . $voiceDir . ' недоступен для записи — голос можно поставить позже во вкладке «Модели».');
    } else {
        $modelBase = $vName === 'luka'
            ? 'https://huggingface.co/superkeka/piper-tts-luka/resolve/main/ru/ru_RU/luka/' . $vQuality
            : 'https://huggingface.co/rhasspy/piper-voices/resolve/main/ru/ru_RU/' . $vName . '/' . $vQuality;
        foreach (array($vBase . '.onnx', $vBase . '.onnx.json') as $f) {
            $dst = $voiceDir . '/' . $f;
            if (is_file($dst) && filesize($dst) > 0) {
                piperSay('  ' . $f . ' уже загружен');
                continue;
            }
            piperSay('  загрузка ' . $f);
            $err = PiperEngine::download($modelBase . '/' . $f, $dst . '.part');
            if ($err === null && @rename($dst . '.part', $dst)) continue;
            @unlink($dst . '.part');
            piperSay('  не удалось загрузить ' . $f . ($err !== null ? ' (' . $err . ')' : '') .
                ' — голос можно поставить позже во вкладке «Модели».');
        }
    }

    piperSay('Done');
    @fclose($LOG);
    exit(0);
} catch (Throwable $e) {
    piperSay('FAILED: ' . $e->getMessage());
    @fclose($LOG);
    exit(1);
}
