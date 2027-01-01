<?php

/**
 * TTS type «piper_tts» for the terminals module: speech from the server speaker.
 *
 * terminals takes the type from this file name and creates class
 * <type>_tts, older cores create <type>. The latter is the module class itself,
 * so it is loaded here and passes say() / ask() on to piper_tts_tts.
 */
if (!class_exists('piper_tts', false)) include_once DIR_MODULES . 'piper_tts/piper_tts.class.php';

class piper_tts_tts extends tts_addon
{
    private $cfg = null;

    private function loadConfig()
    {
        if ($this->cfg !== null) {
            return $this->cfg;
        }
        $this->cfg = array(
            'PIPER_BIN'        => '/usr/local/bin/piper',
            'MODELS_DIR'       => '/opt/piper/voices',
            'MODEL'            => 'ru_RU-irina-medium',
            'LENGTH_SCALE'     => '0.95',
            'SENTENCE_SILENCE' => '0.15',
            'THREADS'          => '0',
        );
        $row = SQLSelectOne("SELECT DATA FROM project_modules WHERE NAME='piper_tts'");
        if (!empty($row['DATA'])) {
            $cfg = @unserialize($row['DATA']);
            if (is_array($cfg)) {
                foreach ($this->cfg as $k => $v) {
                    if (!empty($cfg[$k])) {
                        $this->cfg[$k] = $cfg[$k];
                    }
                }
            }
        }
        // Модульному конфигу, как и основному модулю, достаётся «голое» имя
        // голоса после переключения из удалённого режима: терминалам нужно
        // собрать полный путь к .onnx, иначе Piper не найдёт модель.
        $this->cfg['MODEL'] = $this->resolveModelPath($this->cfg['MODEL']);
        return $this->cfg;
    }

    /**
     * MODEL приводится к форме, нужной текущему режиму: удалённому серверу —
     * имя голоса, локальному Piper — путь к .onnx внутри MODELS_DIR (голое имя
     * иначе падает с PermissionError в рабочем каталоге piper). Всё, что уже
     * в нужной форме, возвращается как есть.
     */
    private function resolveModelPath($model)
    {
        $model = trim((string)$model);
        if ($model === '') {
            return $model;
        }
        if ($this->isRemoteMode($this->cfg['PIPER_BIN'])) {
            return strpos($model, '/') === false ? $model : basename($model, '.onnx');
        }
        if (strpos($model, '/') !== false) {
            return $model;
        }
        $dir = trim((string)$this->cfg['MODELS_DIR']);
        if ($dir === '') return $model;
        $name = basename($model, '.onnx');
        foreach (array($dir . '/' . $name . '/' . $name . '.onnx', $dir . '/' . $name . '.onnx') as $candidate) {
            if (is_file($candidate)) return $candidate;
        }
        $found = glob($dir . '/*/' . $name . '.onnx');
        if (is_array($found) && isset($found[0])) return $found[0];
        $found = glob($dir . '/' . $name . '*.onnx');
        if (is_array($found) && isset($found[0])) return $found[0];
        return $model;
    }

    private function isRemoteMode($bin)
    {
        $bin = trim($bin);
        if ($bin === '') return false;
        if ($bin[0] === '/' || $bin[0] === '.' || strpos($bin, '\\') !== false) return false;
        return (bool)preg_match('/[.:\d]/', $bin);
    }

    /** Runs a shell command and waits for it (safe_exec of the core only queues it). */
    private function run($cmd, &$output = '')
    {
        $lines = array();
        $rc = -1;
        @exec($cmd, $lines, $rc);
        $output = trim(implode("\n", $lines));
        return $rc;
    }

    private function haveCmd($cmd)
    {
        static $cache = array();
        if (!isset($cache[$cmd])) {
            $cache[$cmd] = $this->run('command -v ' . escapeshellarg($cmd) . ' 2>/dev/null') === 0;
        }
        return $cache[$cmd];
    }

    /**
     * Нормализация текста (числа, единицы, часовые пояса) и очистка пунктуации
     * берутся из основного модуля, чтобы терминалы и браузер звучали одинаково.
     */
    private function prepare($phrase)
    {
        $file = DIR_MODULES . 'piper_tts/piper_tts.class.php';
        if (file_exists($file)) {
            include_once $file;
            if (class_exists('piper_tts', false)) {
                $text = piper_tts::cleanText($phrase);
                if ($text !== '') {
                    return $text;
                }
            }
        }
        return trim(preg_replace('/\s+/u', ' ', (string)$phrase));
    }

    private function synthesizeLocal($cfg, $text, $wav)
    {
        $run = PiperEngine::command($cfg['PIPER_BIN']);
        $txt = $wav . '.txt';
        file_put_contents($txt, $text);
        $cmd = $run .
            ' --model ' . escapeshellarg($cfg['MODEL']) .
            ' --length-scale ' . escapeshellarg($cfg['LENGTH_SCALE']) .
            ' --sentence-silence ' . escapeshellarg($cfg['SENTENCE_SILENCE']) .
            ' --noise-scale 0.667 --noise-w 0.8' .
            PiperEngine::threadsArg($cfg['PIPER_BIN'], $cfg['THREADS']) .
            ' --output-file ' . escapeshellarg($wav) . ' < ' . escapeshellarg($txt) . ' 2>&1';
        $rc = $this->run($cmd, $out);
        @unlink($txt);
        if ($rc !== 0) DebMes('piper_tts: piper rc=' . $rc . ' ' . substr($out, 0, 300), 'terminals');
        return $rc === 0 && file_exists($wav) && filesize($wav) > 0;
    }

    private function synthesizeRemote($cfg, $text, $wav)
    {
        $addr = $cfg['PIPER_BIN'];
        if (strpos($addr, ':') === false) {
            $addr .= ':5000';
        }
        $payload = json_encode(array(
            'text' => $text,
            'voice' => $cfg['MODEL'],
            'length_scale' => (float)$cfg['LENGTH_SCALE'],
            'noise_scale' => 0.667,
            'length_w_scale' => 0.8,
        ));
        $fp = fopen($wav, 'w');
        if (!$fp) return false;
        $ch = curl_init("http://$addr/");
        curl_setopt_array($ch, array(
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FILE => $fp,
        ));
        $res = curl_exec($ch);
        curl_close($ch);
        fclose($fp);
        return $res !== false && file_exists($wav) && filesize($wav) > 0;
    }

    /**
     * Tries the players in turn until one succeeds. Android: own player first;
     * paplay is often there in Termux, but without a running PulseAudio.
     */
    private function playFile($file)
    {
        $players = array();
        if (PiperEngine::isAndroid()) {
            $own = PiperEngine::playerPath();
            if ($own !== '') $players[PiperEngine::playerName()] = PiperEngine::command($own) . ' -q';
            if ($this->haveCmd('play-audio')) $players['play-audio'] = 'play-audio';
        }
        foreach (array('paplay' => 'paplay', 'aplay' => 'aplay -q',
                     'ffplay' => 'ffplay -nodisp -autoexit -loglevel quiet') as $name => $cmd) {
            if ($this->haveCmd($name)) $players[$name] = $cmd;
        }
        foreach ($players as $name => $cmd) {
            $rc = $this->run($cmd . ' ' . escapeshellarg($file) . ' 2>&1', $out);
            if ($rc === 0) return true;
            DebMes('piper_tts: ' . $name . ' rc=' . $rc . ' ' . substr($out, 0, 300), 'terminals');
        }
        if (!$players) DebMes('piper_tts: no audio player on the server', 'terminals');
        return false;
    }

    private function playPhraseDirect($phrase)
    {
        $cfg = $this->loadConfig();
        $text = $this->prepare($phrase);
        if ($text === '') {
            return false;
        }

        $remote = $this->isRemoteMode($cfg['PIPER_BIN']);
        if (!$remote && !is_executable($cfg['PIPER_BIN'])) {
            DebMes('piper_tts: piper not executable', 'terminals');
            return false;
        }

        $base = tempnam(sys_get_temp_dir(), 'piper_');
        $wav = $base . '.wav';
        // tempnam уже создал файл; синтезатору нужен путь без .wav,
        // поэтому временный файл убираем сразу.
        @unlink($base);

        $ok = $remote
            ? $this->synthesizeRemote($cfg, $text, $wav)
            : $this->synthesizeLocal($cfg, $text, $wav);

        if (!$ok) {
            if (file_exists($wav)) @unlink($wav);
            DebMes('piper_tts: synthesis failed', 'terminals');
            return false;
        }

        $played = $this->playFile($wav);
        @unlink($wav);
        return $played;
    }

    /**
     * Параллельные события SAY приходят почти одновременно, и фразы начинают
     * звучать внахлёст. Блокировка сериализует воспроизведение: следующая фраза
     * стартует только после завершения предыдущей.
     */
    private function lockPlayback()
    {
        $fp = @fopen(sys_get_temp_dir() . '/piper_tts_play.lock', 'c');
        if ($fp) {
            @flock($fp, LOCK_EX);
        }
        return $fp;
    }

    private function unlockPlayback($fp)
    {
        if ($fp) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    public function say($phrase, $level = 0)
    {
        $lock = $this->lockPlayback();
        $result = $this->playPhraseDirect($phrase);
        $this->unlockPlayback($lock);
        return $result;
    }

    // No sayCached(): on sayTo() terminals calls say() as well, the phrase would
    // sound twice.
}
