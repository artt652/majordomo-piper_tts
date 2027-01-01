<?php
/**
 * Prebuilt Piper engine (artt652/piper-engine): platform detection, download
 * by native/sources.tsv with sha256 checks, install and launch.
 * Pure PHP: no shell tools needed for the install itself.
 */
class PiperEngine
{
    const MARK = 'piper-engine.json';

    public static function isWindows()
    {
        return DIRECTORY_SEPARATOR === '\\';
    }

    public static function isAndroid()
    {
        return !self::isWindows() &&
            (getenv('ANDROID_ROOT') !== false || is_file('/system/bin/linker64') || is_file('/system/bin/linker'));
    }

    public static function arch()
    {
        if (self::isWindows()) {
            $pa = strtoupper((string)(getenv('PROCESSOR_ARCHITEW6432') ?: getenv('PROCESSOR_ARCHITECTURE')));
            if ($pa === 'AMD64' || $pa === 'EM64T') return 'x86_64';
            if ($pa === 'ARM64') return 'aarch64';
            if ($pa === 'X86') return 'x86';
        }
        $m = strtolower(php_uname('m'));
        if (in_array($m, array('x86_64', 'amd64', 'x64'), true)) return 'x86_64';
        if (in_array($m, array('aarch64', 'arm64', 'armv8b', 'aarch64_be'), true)) return 'aarch64';
        if (in_array($m, array('armv7l', 'armv8l', 'armv7', 'arm', 'armhf'), true)) return 'armv7l';
        if (preg_match('/^i[3-6]86$/', $m)) return 'x86';
        return $m;
    }

    /** Prebuilt directory name: x86_64, android-aarch64, windows-x86_64, ... */
    public static function platform()
    {
        $arch = self::arch();
        if (self::isWindows()) return 'windows-' . $arch;
        if (self::isAndroid()) return 'android-' . $arch;
        return $arch;
    }

    public static function binName()
    {
        return self::isWindows() ? 'piper_cli.exe' : 'piper_cli';
    }

    /** Android WAV player (AAudio / OpenSL ES) from artt652/sanotts-engine. */
    public static function playerName()
    {
        return 'sanotts_play';
    }

    public static function trimDir($dir)
    {
        $dir = (string)$dir;
        return preg_match('#^([A-Za-z]:)?[\\\\/]$#', $dir) ? $dir : rtrim($dir, '/\\');
    }

    /** Engine home: <site>/cms/piper_tts (writable by the web server, no root needed). */
    public static function baseDir()
    {
        $root = defined('ROOT') ? ROOT : dirname(dirname(dirname(dirname(__FILE__)))) . '/';
        return self::trimDir($root) . '/cms/piper_tts';
    }

    public static function sources()
    {
        static $rows = null;
        if ($rows !== null) return $rows;
        $rows = array();
        $f = dirname(dirname(__FILE__)) . '/native/sources.tsv';
        foreach ((array)@file($f, FILE_IGNORE_NEW_LINES) as $line) {
            if ($line === '' || $line[0] === '#') continue;
            $c = explode("\t", $line);
            if (count($c) >= 6) $rows[] = $c;
        }
        return $rows;
    }

    /** sources.tsv rows of one kind ('engine' and 'player' for this platform, or 'data'). */
    public static function rows($kind)
    {
        $out = array();
        foreach (self::sources() as $c) {
            if ($c[0] !== $kind) continue;
            if ($kind !== 'data' && $c[1] !== self::platform()) continue;
            $out[] = $c;
        }
        return $out;
    }

    public static function platforms()
    {
        $p = array();
        foreach (self::sources() as $c) if ($c[0] === 'engine') $p[$c[1]] = true;
        return array_keys($p);
    }

    /** Engine release pinned in sources.tsv: short commit of artt652/piper-engine. */
    public static function release()
    {
        $head = (string)@file_get_contents(dirname(dirname(__FILE__)) . '/native/sources.tsv', false, null, 0, 4096);
        return preg_match('/piper-engine commit ([0-9a-f]{7})/', $head, $m) ? $m[1] : '';
    }

    public static function installedRelease($base = null)
    {
        $base = self::trimDir($base === null ? self::baseDir() : $base);
        $j = @json_decode((string)@file_get_contents($base . '/' . self::MARK), true);
        return is_array($j) && isset($j['release']) ? (string)$j['release'] : '';
    }

    public static function supported()
    {
        return count(self::rows('engine')) > 0;
    }

    public static function matches($file, array $c)
    {
        return is_file($file) && filesize($file) == (int)$c[3] && hash_file('sha256', $file) === $c[4];
    }

    /** Directory with piper_cli: BASE/bin or the one recorded in BASE/.bindir (Android). */
    public static function binDir($base = null)
    {
        $base = self::trimDir($base === null ? self::baseDir() : $base);
        $f = $base . '/.bindir';
        if (is_file($f)) {
            $d = self::trimDir(trim((string)@file_get_contents($f)));
            if ($d !== '' && is_dir($d)) return $d;
        }
        return $base . '/bin';
    }

    public static function binPath($base = null)
    {
        return self::binDir($base) . '/' . self::binName();
    }

    /** Installed Android player or ''. */
    public static function playerPath($base = null)
    {
        if (!self::isAndroid()) return '';
        $f = self::binDir($base) . '/' . self::playerName();
        return is_file($f) ? $f : '';
    }

    /**
     * Installed engine and its files match sources.tsv. Hashes are remembered
     * by size and mtime (BASE/.verified): the status page polls this often.
     */
    public static function upToDate($base = null)
    {
        $base = self::trimDir($base === null ? self::baseDir() : $base);
        $dir = self::binDir($base);
        $rows = self::rows('engine');
        if (!$rows) return false;
        $rows = array_merge($rows, self::rows('player'));
        $cacheFile = $base . '/.verified';
        $cache = @json_decode((string)@file_get_contents($cacheFile), true);
        if (!is_array($cache)) $cache = array();
        $ok = true;
        $dirty = false;
        foreach ($rows as $c) {
            $f = $dir . '/' . $c[2];
            clearstatcache(true, $f);
            if (!is_file($f) || filesize($f) != (int)$c[3]) { $ok = false; break; }
            $key = filesize($f) . ':' . filemtime($f);
            if (!isset($cache[$f]) || $cache[$f]['key'] !== $key) {
                $cache[$f] = array('key' => $key, 'sha' => (string)hash_file('sha256', $f));
                $dirty = true;
            }
            if ($cache[$f]['sha'] !== $c[4]) { $ok = false; break; }
        }
        if ($dirty) @file_put_contents($cacheFile, json_encode($cache));
        return $ok;
    }

    /**
     * Shell-escaped launch prefix for $bin: the Android linker when the dir is
     * marked. On Android our own programs run without LD_LIBRARY_PATH and
     * LD_PRELOAD: a web server app (KSWEB) passes its own libraries there, and
     * they break the system ones (OpenSL ES).
     */
    public static function command($bin)
    {
        $cmd = escapeshellarg($bin);
        if (!self::isWindows()) {
            $mark = dirname($bin) . '/.linker';
            if (is_file($mark)) {
                $l = trim((string)@file_get_contents($mark));
                if ($l !== '' && is_file($l)) $cmd = escapeshellarg($l) . ' ' . $cmd;
            }
            if (self::isAndroid() && in_array(basename($bin), array(self::binName(), self::playerName()), true)) {
                $cmd = 'unset LD_LIBRARY_PATH LD_PRELOAD; ' . $cmd;
            }
        }
        return $cmd;
    }

    /** ' --threads N' when set and $bin is an installed engine that knows the option. */
    public static function threadsArg($bin, $threads)
    {
        $threads = (int)$threads;
        if ($threads < 1 || self::trimDir(dirname($bin)) !== self::binDir()) return '';
        $j = @json_decode((string)@file_get_contents(self::baseDir() . '/' . self::MARK), true);
        return is_array($j) && !empty($j['threads']) ? ' --threads ' . min($threads, 64) : '';
    }

    /** Runs $bin --help; null when it works, else the reason. */
    public static function probe($bin)
    {
        if (!is_file($bin)) return 'нет файла ' . $bin;
        $out = array();
        @exec(self::command($bin) . ' --help 2>&1', $out, $rc);
        $text = implode("\n", $out);
        if ($rc === 0 && stripos($text, 'usage: piper') !== false) return null;
        $text = trim(preg_replace('/\s+/', ' ', $text));
        return 'rc=' . $rc . ($text !== '' ? ', ' . substr($text, 0, 200) : '');
    }

    // ------------------------------------------------------------------
    // Install
    // ------------------------------------------------------------------

    /**
     * Downloads (cache: BASE/engine/<platform>, BASE/engine/espeak-ng-data) and
     * installs piper_cli with libraries and espeak-ng-data into one directory.
     * Returns the program path; throws Exception with the reason.
     */
    public static function install($base, $log)
    {
        $base = self::trimDir($base);
        $plat = self::platform();
        $rows = self::rows('engine');
        if (!$rows) {
            throw new Exception('нет готового движка для ' . $plat . ' (' . php_uname('s') . ' ' . php_uname('m') .
                '). Есть: ' . implode(' ', self::platforms()));
        }
        $cache = $base . '/engine/' . $plat;
        $dataCache = $base . '/engine/espeak-ng-data';
        self::mkdirs($cache);

        call_user_func($log, 'движок ' . $plat . ': ' . count($rows) . ' файла');
        foreach ($rows as $c) {
            self::obtain($c, $cache . '/' . $c[2], $log);
        }
        // The player is optional: speech in the browser works without it.
        foreach (self::rows('player') as $c) {
            try {
                self::obtain($c, $cache . '/' . $c[2], $log);
                $rows[] = $c;
            } catch (Exception $e) {
                call_user_func($log, '  плеер ' . $c[2] . ' не загружен: ' . $e->getMessage());
            }
        }
        $data = self::rows('data');
        call_user_func($log, 'данные espeak-ng: ' . count($data) . ' файлов');
        $got = 0;
        foreach ($data as $c) {
            if (self::obtain($c, $dataCache . '/' . $c[2], null)) $got++;
        }
        if ($got) call_user_func($log, '  скачано ' . $got);

        $dirs = array($base . '/bin');
        if (self::isAndroid()) $dirs = array_merge($dirs, self::execDirCandidates());
        $errs = array();
        foreach ($dirs as $dir) {
            foreach (self::isAndroid() ? array('', self::androidLinker()) : array('') as $linker) {
                if ($linker === null) continue;
                $err = self::place($rows, $cache, $dataCache, $dir, $linker);
                if ($err === null) {
                    if ($dir === $base . '/bin') @unlink($base . '/.bindir');
                    else @file_put_contents($base . '/.bindir', $dir);
                    @file_put_contents($base . '/' . self::MARK, json_encode(array(
                        'platform' => $plat, 'release' => self::release(), 'bin' => $dir . '/' . self::binName(),
                        'linker' => $linker, 'threads' => 1, 't' => time())));
                    call_user_func($log, 'движок запускается: ' . $dir . '/' . self::binName() . ($linker !== '' ? ' (через ' . $linker . ')' : ''));
                    return $dir . '/' . self::binName();
                }
                $errs[] = $dir . ($linker !== '' ? ' + ' . $linker : '') . ': ' . $err;
                call_user_func($log, '  ' . end($errs));
            }
        }
        throw new Exception('движок не запускается: ' . implode('; ', $errs));
    }

    /** Copies the engine into $dir and probes it. null on success. */
    private static function place(array $rows, $cache, $dataCache, $dir, $linker)
    {
        try {
            self::mkdirs($dir);
        } catch (Exception $e) {
            return $e->getMessage();
        }
        foreach ($rows as $c) {
            $dst = $dir . '/' . $c[2];
            if (self::matches($dst, $c)) continue;
            $new = $dst . '.new';
            if (!@copy($cache . '/' . $c[2], $new)) return 'не удалось записать ' . $new;
            @chmod($new, 0755);
            if (!@rename($new, $dst)) {
                usleep(500000);
                @unlink($dst);
                if (!@rename($new, $dst)) { @unlink($new); return 'не удалось заменить ' . $dst . ' (занят?)'; }
            }
        }
        $err = self::copyTree($dataCache, $dir . '/espeak-ng-data');
        if ($err !== null) return $err;
        if ($linker !== '') @file_put_contents($dir . '/.linker', $linker);
        else @unlink($dir . '/.linker');
        return self::probe($dir . '/' . self::binName());
    }

    public static function androidLinker()
    {
        $l = (strpos(self::platform(), 'armv7') !== false) ? '/system/bin/linker' : '/system/bin/linker64';
        return is_file($l) ? $l : null;
    }

    /** Android: app-private dirs where programs may run (not /storage). */
    public static function execDirCandidates()
    {
        $roots = array();
        $paths = array(defined('PHP_BINARY') ? PHP_BINARY : '', (string)php_ini_loaded_file(), (string)ini_get('extension_dir'),
            (string)getenv('HOME'), (string)getenv('TMPDIR'), (string)sys_get_temp_dir(), (string)getenv('PREFIX'));
        foreach ($paths as $p) {
            if ($p !== '' && preg_match('#^(/data/(?:data|user/\d+)/[^/]+)#', $p, $m)) $roots[$m[1]] = true;
        }
        $c = array();
        foreach (array_keys($roots) as $r) {
            $c[] = $r . '/files/piper_tts/bin';
            $c[] = $r . '/piper_tts/bin';
        }
        foreach (array(getenv('HOME'), getenv('TMPDIR'), sys_get_temp_dir()) as $d) {
            $d = (string)$d;
            if ($d !== '' && !preg_match('#^/(storage|sdcard|mnt/sdcard)#', $d)) $c[] = self::trimDir($d) . '/piper_tts/bin';
        }
        return array_values(array_unique($c));
    }

    private static function mkdirs($dir)
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new Exception('нет прав на создание ' . $dir);
        if (!is_writable($dir)) throw new Exception('каталог ' . $dir . ' недоступен для записи');
    }

    private static function copyTree($src, $dst)
    {
        if (!is_dir($src)) return 'нет ' . $src;
        if (!is_dir($dst) && !@mkdir($dst, 0755, true)) return 'нет прав на создание ' . $dst;
        foreach (scandir($src) as $f) {
            if ($f === '.' || $f === '..') continue;
            $s = $src . '/' . $f;
            $d = $dst . '/' . $f;
            if (is_dir($s)) {
                $err = self::copyTree($s, $d);
                if ($err !== null) return $err;
            } elseif (!is_file($d) || filesize($d) !== filesize($s) || hash_file('sha256', $d) !== hash_file('sha256', $s)) {
                if (!@copy($s, $d)) return 'не удалось записать ' . $d;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Download
    // ------------------------------------------------------------------

    /** Ensures $dest matches row $c; returns true if it had to be downloaded. */
    private static function obtain(array $c, $dest, $log)
    {
        if (self::matches($dest, $c)) return false;
        self::mkdirs(dirname($dest));
        $gz = isset($c[6]) && $c[6] !== '';
        if ($log) call_user_func($log, '  ' . $c[2] . ' (' . round($c[3] / 1048576, 1) . ' МБ)');
        $tmp = $dest . ($gz ? '.gz' : '.dl');
        $err = self::fetch($c[5], $tmp, $gz ? $c[6] : $c[4], $log);
        if ($err !== null) throw new Exception($err);
        if ($gz) {
            $err = self::gunzip($tmp, $dest . '.part');
            @unlink($tmp);
            if ($err !== null) throw new Exception($err);
            $tmp = $dest . '.part';
        }
        if (!self::matches($tmp, $c)) {
            @unlink($tmp);
            throw new Exception($c[2] . ': неверная контрольная сумма после распаковки');
        }
        @unlink($dest);
        if (!@rename($tmp, $dest)) throw new Exception('не удалось записать ' . $dest);
        return true;
    }

    private static function gunzip($src, $dst)
    {
        if (!function_exists('gzopen')) return 'нет расширения zlib для распаковки .gz';
        $in = @gzopen($src, 'rb');
        $out = $in ? @fopen($dst, 'wb') : false;
        if (!$in || !$out) {
            if ($in) gzclose($in);
            return 'не удалось распаковать ' . $src;
        }
        while (!gzeof($in)) {
            $buf = gzread($in, 1048576);
            if ($buf === false || fwrite($out, $buf) === false) { gzclose($in); fclose($out); return 'ошибка распаковки ' . $src; }
        }
        gzclose($in);
        fclose($out);
        return null;
    }

    /** Raw GitHub URL first, then jsDelivr; every copy is checked by sha256. */
    public static function fetch($url, $dest, $sha, $log = null)
    {
        $urls = array($url);
        if (preg_match('#^https://raw\.githubusercontent\.com/([^/]+)/([^/]+)/([^/]+)/(.+)$#', $url, $m)) {
            $urls[] = 'https://cdn.jsdelivr.net/gh/' . $m[1] . '/' . $m[2] . '@' . $m[3] . '/' . $m[4];
        }
        $errs = array();
        foreach ($urls as $i => $u) {
            for ($try = 0; $try < 2; $try++) {
                if (($i > 0 || $try > 0) && $log) call_user_func($log, '  повтор: ' . $u);
                $err = self::fetchOne($u, $dest, $sha);
                if ($err === null) return null;
                $errs[] = $err;
            }
        }
        return implode('; ', array_unique($errs));
    }

    private static function fetchOne($url, $dest, $sha)
    {
        static $noVerify = false;
        $part = $dest . '.part';
        @unlink($part);
        $err = self::download($url, $part, !$noVerify);
        if ($err !== null && !$noVerify && preg_match('/SSL|certificate|issuer|CA file|crypto/i', $err)) {
            $noVerify = true;
            $err = self::download($url, $part, false);
        }
        if ($err !== null) { @unlink($part); return $err; }
        $got = (string)@hash_file('sha256', $part);
        if ($got !== $sha) { @unlink($part); return basename($dest) . ': неверная контрольная сумма'; }
        @unlink($dest);
        return @rename($part, $dest) ? null : 'не удалось записать ' . $dest;
    }

    public static function download($url, $part, $verify = true)
    {
        if (function_exists('curl_init')) {
            $fp = @fopen($part, 'wb');
            if (!$fp) return 'не удалось записать ' . $part;
            $ch = curl_init($url);
            curl_setopt_array($ch, array(CURLOPT_FILE => $fp, CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 900, CURLOPT_FAILONERROR => true,
                CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_USERAGENT => 'piper_tts'));
            $ok = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            fclose($fp);
            return $ok ? null : $url . ': ' . ($err !== '' ? $err : 'ошибка загрузки');
        }
        if (ini_get('allow_url_fopen') && in_array('https', stream_get_wrappers(), true)) {
            $ctx = stream_context_create(array(
                'http' => array('timeout' => 60, 'follow_location' => 1, 'user_agent' => 'piper_tts'),
                'ssl' => array('verify_peer' => $verify, 'verify_peer_name' => $verify),
            ));
            $in = @fopen($url, 'rb', false, $ctx);
            if (!$in) return $url . ': ' . (($e = error_get_last()) ? $e['message'] : 'ошибка загрузки');
            $out = @fopen($part, 'wb');
            $ok = $out && stream_copy_to_stream($in, $out) !== false;
            fclose($in);
            if ($out) fclose($out);
            return $ok ? null : 'не удалось записать ' . $part;
        }
        return 'нечем скачивать: нужен php-curl или allow_url_fopen с openssl';
    }
}
