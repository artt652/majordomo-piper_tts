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

    /** The same file as for the browser: dictionary, loudness, leading silence and cache. */
    private function playPhraseDirect($phrase)
    {
        $module = new piper_tts();
        $file = $module->speechFile($phrase);
        if ($file === null) {
            DebMes('piper_tts: synthesis failed, see the piper_tts log', 'terminals');
            return false;
        }
        return $this->playFile($file);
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
