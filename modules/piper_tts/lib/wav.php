<?php
/**
 * PCM16 mono WAV post-processing without ffmpeg: lead silence, loudness
 * normalization (ITU-R BS.1770 gated integrated loudness, look-ahead peak
 * limiter) and concatenation with silence gaps.
 */
class PiperWav
{
    const CHUNK = 8192;
    const MAX_GAIN = 31.6;

    /** @return array|null array('rate' => int, 'data' => string) */
    public static function read($path)
    {
        $raw = @file_get_contents($path);
        if (!is_string($raw) || strlen($raw) < 44 || substr($raw, 0, 4) !== 'RIFF' || substr($raw, 8, 4) !== 'WAVE') {
            return null;
        }
        $len = strlen($raw);
        $pos = 12;
        $fmt = null;
        while ($pos + 8 <= $len) {
            $id = substr($raw, $pos, 4);
            $h = unpack('Vsize', substr($raw, $pos + 4, 4));
            $size = $h['size'];
            $body = $pos + 8;
            if ($id === 'fmt ' && $size >= 16) {
                $fmt = unpack('vformat/vchannels/Vrate/Vbyterate/vblock/vbits', substr($raw, $body, 16));
            } elseif ($id === 'data') {
                if (!$fmt || $fmt['format'] != 1 || $fmt['channels'] != 1 || $fmt['bits'] != 16 || $fmt['rate'] <= 0) {
                    return null;
                }
                // Streamed WAVs may carry a placeholder size.
                $size = min($size, $len - $body);
                $size -= $size % 2;
                return array('rate' => (int)$fmt['rate'], 'data' => substr($raw, $body, $size));
            }
            $pos = $body + $size + ($size % 2);
        }
        return null;
    }

    public static function write($path, $rate, $data)
    {
        $n = strlen($data);
        $hdr = 'RIFF' . pack('V', 36 + $n) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16)
            . 'data' . pack('V', $n);
        $tmp = $path . '.part';
        if (@file_put_contents($tmp, $hdr . $data) !== 36 + 8 + $n) {
            @unlink($tmp);
            return false;
        }
        return @rename($tmp, $path);
    }

    public static function silence($rate, $seconds)
    {
        return str_repeat("\0\0", max(0, (int)round($rate * $seconds)));
    }

    /** Integrated loudness in LUFS, or null for silence / too-quiet input. */
    public static function loudness($data, $rate)
    {
        $n = intdiv(strlen($data), 2);
        if ($n === 0) return null;

        // K-weighting: high shelf + high pass, coefficients for any sample rate.
        $k = tan(M_PI * 1681.974450955533 / $rate);
        $q = 0.7071752369554196;
        $vh = pow(10, 3.999843853973347 / 20);
        $vb = pow($vh, 0.4996667741545416);
        $a0 = 1 + $k / $q + $k * $k;
        $sb0 = ($vh + $vb * $k / $q + $k * $k) / $a0;
        $sb1 = 2 * ($k * $k - $vh) / $a0;
        $sb2 = ($vh - $vb * $k / $q + $k * $k) / $a0;
        $sa1 = 2 * ($k * $k - 1) / $a0;
        $sa2 = (1 - $k / $q + $k * $k) / $a0;
        $k = tan(M_PI * 38.13547087602444 / $rate);
        $q = 0.5003270373238773;
        $a0 = 1 + $k / $q + $k * $k;
        $ha1 = 2 * ($k * $k - 1) / $a0;
        $ha2 = (1 - $k / $q + $k * $k) / $a0;

        // Squared samples summed per 100 ms step; 400 ms blocks, 75% overlap.
        $step = max(1, (int)round($rate * 0.1));
        $steps = array();
        $acc = 0.0;
        $cnt = 0;
        $x1 = $x2 = $y1 = $y2 = $z1 = $z2 = 0.0;
        for ($off = 0; $off < $n; $off += self::CHUNK) {
            $s = unpack('v*', substr($data, $off * 2, min(self::CHUNK, $n - $off) * 2));
            foreach ($s as $v) {
                $x = ($v >= 32768 ? $v - 65536 : $v) / 32768.0;
                $y = $sb0 * $x + $sb1 * $x1 + $sb2 * $x2 - $sa1 * $y1 - $sa2 * $y2;
                $x2 = $x1; $x1 = $x;
                $z = $y - 2 * $y1 + $y2 - $ha1 * $z1 - $ha2 * $z2;
                $y2 = $y1; $y1 = $y;
                $z2 = $z1; $z1 = $z;
                $acc += $z * $z;
                if (++$cnt === $step) {
                    $steps[] = $acc;
                    $acc = 0.0;
                    $cnt = 0;
                }
            }
        }

        $blocks = array();
        $total = count($steps);
        if ($total < 4) {
            // Shorter than one block: measure the whole signal.
            $blocks[] = (array_sum($steps) + $acc) / $n;
        } else {
            for ($i = 0; $i + 4 <= $total; $i++) {
                $blocks[] = ($steps[$i] + $steps[$i + 1] + $steps[$i + 2] + $steps[$i + 3]) / (4 * $step);
            }
        }

        $gated = self::gate($blocks, pow(10, (-70 + 0.691) / 10));
        if (!$gated) return null;
        $rel = (array_sum($gated) / count($gated)) * 0.1;
        $gated = self::gate($gated, $rel);
        if (!$gated) return null;
        return -0.691 + 10 * log10(array_sum($gated) / count($gated));
    }

    private static function gate($blocks, $min)
    {
        $out = array();
        foreach ($blocks as $b) {
            if ($b > $min) $out[] = $b;
        }
        return $out;
    }

    public static function peak($data)
    {
        $peak = 0;
        $n = intdiv(strlen($data), 2);
        for ($off = 0; $off < $n; $off += self::CHUNK) {
            foreach (unpack('v*', substr($data, $off * 2, min(self::CHUNK, $n - $off) * 2)) as $v) {
                $a = $v >= 32768 ? 65536 - $v : $v;
                if ($a > $peak) $peak = $a;
            }
        }
        return $peak / 32768.0;
    }

    public static function gain($data, $g)
    {
        $out = '';
        $n = intdiv(strlen($data), 2);
        for ($off = 0; $off < $n; $off += self::CHUNK) {
            $s = unpack('v*', substr($data, $off * 2, min(self::CHUNK, $n - $off) * 2));
            foreach ($s as $i => $v) {
                $y = (int)round(($v >= 32768 ? $v - 65536 : $v) * $g);
                $s[$i] = $y > 32767 ? 32767 : ($y < -32768 ? -32768 : $y);
            }
            $out .= pack('v*', ...$s);
        }
        return $out;
    }

    /**
     * Gain to $target LUFS; peaks above $ceilDb dBFS are held down by a
     * look-ahead limiter (5 ms attack ramp, 50 ms release).
     */
    public static function normalize($data, $rate, $target = -16.0, $ceilDb = -1.5)
    {
        $l = self::loudness($data, $rate);
        $peak = self::peak($data);
        if ($l === null || $peak <= 0) return $data;
        $g = min(pow(10, ($target - $l) / 20), self::MAX_GAIN);
        $ceil = pow(10, $ceilDb / 20);
        if ($peak * $g <= $ceil) {
            return abs($g - 1) < 0.001 ? $data : self::gain($data, $g);
        }
        return self::limit($data, $rate, $g, $ceil * 32768.0);
    }

    private static function limit($data, $rate, $g, $ceil)
    {
        $n = intdiv(strlen($data), 2);
        $chunks = (int)ceil($n / self::CHUNK);
        $up = $g / max(1, (int)round($rate * 0.005));
        $env = array();

        // Backward pass: allowed gain, ramping down ahead of each peak.
        $a = $g;
        for ($c = $chunks - 1; $c >= 0; $c--) {
            $s = array_values(unpack('v*', substr($data, $c * self::CHUNK * 2, self::CHUNK * 2)));
            $out = array();
            for ($i = count($s) - 1; $i >= 0; $i--) {
                $v = $s[$i];
                $x = $v >= 32768 ? 65536 - $v : $v;
                $r = $x > 0 ? min($g, $ceil / $x) : $g;
                $a = min($r, $a + $up);
                $out[$i] = $a;
            }
            ksort($out);
            $env[$c] = pack('g*', ...$out);
        }

        // Forward pass: smooth release, apply.
        $k = 1 - exp(-1 / ($rate * 0.05));
        $b = $g;
        $res = '';
        for ($c = 0; $c < $chunks; $c++) {
            $s = array_values(unpack('v*', substr($data, $c * self::CHUNK * 2, self::CHUNK * 2)));
            $e = array_values(unpack('g*', $env[$c]));
            unset($env[$c]);
            foreach ($s as $i => $v) {
                $b = min($e[$i], $b + ($g - $b) * $k);
                $y = (int)round(($v >= 32768 ? $v - 65536 : $v) * $b);
                $s[$i] = $y > 32767 ? 32767 : ($y < -32768 ? -32768 : $y);
            }
            $res .= pack('v*', ...$s);
        }
        return $res;
    }

    /** In-place: normalize and prepend $lead seconds of silence. */
    public static function postProcess($path, $lead, $target = -16.0, $ceilDb = -1.5)
    {
        $w = self::read($path);
        if (!$w) return false;
        $data = self::normalize($w['data'], $w['rate'], $target, $ceilDb);
        if ($lead > 0) $data = self::silence($w['rate'], $lead) . $data;
        return self::write($path, $w['rate'], $data);
    }

    /** Joins WAVs of one sample rate with $gap seconds of silence between them. */
    public static function concat(array $parts, $gap, $out)
    {
        $rate = 0;
        $data = '';
        foreach ($parts as $file) {
            $w = self::read($file);
            if (!$w || ($rate && $w['rate'] !== $rate)) return false;
            if ($rate && $gap > 0) $data .= self::silence($rate, $gap);
            $rate = $w['rate'];
            $data .= $w['data'];
        }
        return $rate > 0 && self::write($out, $rate, $data);
    }
}
