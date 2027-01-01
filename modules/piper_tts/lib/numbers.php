<?php
/**
 * Russian reading of dates, time, phones, IP addresses, versions and numbers.
 * Based on the rules by Simkai (golnet1/majordomo-piper_tts, PR 3).
 * All results are words without digits, so a second pass changes nothing.
 */
class PiperNumbers
{
    const MONTHS = 'января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря';

    private static $digits = array('ноль', 'один', 'два', 'три', 'четыре', 'пять', 'шесть', 'семь', 'восемь', 'девять');

    // Prepositions that set the case: gen - genitive, dat - dative.
    private static $cases = array(
        'с' => 'gen', 'со' => 'gen', 'до' => 'gen', 'от' => 'gen', 'после' => 'gen', 'около' => 'gen',
        'к' => 'dat', 'ко' => 'dat',
    );

    public static function plural($n, $forms)
    {
        $n = abs((int)$n) % 100;
        if ($n > 10 && $n < 20) return $forms[2];
        $n %= 10;
        return $n === 1 ? $forms[0] : ($n > 1 && $n < 5 ? $forms[1] : $forms[2]);
    }

    /** Cardinal number, nominative. */
    public static function cardinal($n, $feminine = false)
    {
        $n = (int)$n;
        if ($n < 0) return 'минус ' . self::cardinal(-$n, $feminine);
        if ($n === 0) return 'ноль';
        $out = array();
        foreach (array(
            array(1000000000000, false, array('триллион', 'триллиона', 'триллионов')),
            array(1000000000, false, array('миллиард', 'миллиарда', 'миллиардов')),
            array(1000000, false, array('миллион', 'миллиона', 'миллионов')),
            array(1000, true, array('тысяча', 'тысячи', 'тысяч')),
        ) as $s) {
            if ($n < $s[0]) continue;
            $count = (int)floor($n / $s[0]);
            $n -= $count * $s[0];
            $out[] = ($count > 999 ? self::cardinal($count, $s[1]) : self::below1000($count, $s[1])) . ' ' . self::plural($count, $s[2]);
        }
        if ($n > 0) $out[] = self::below1000($n, $feminine);
        return implode(' ', $out);
    }

    private static function below1000($n, $feminine)
    {
        $teens = array('десять', 'одиннадцать', 'двенадцать', 'тринадцать', 'четырнадцать', 'пятнадцать', 'шестнадцать', 'семнадцать', 'восемнадцать', 'девятнадцать');
        $tens = array('', '', 'двадцать', 'тридцать', 'сорок', 'пятьдесят', 'шестьдесят', 'семьдесят', 'восемьдесят', 'девяносто');
        $hundreds = array('', 'сто', 'двести', 'триста', 'четыреста', 'пятьсот', 'шестьсот', 'семьсот', 'восемьсот', 'девятьсот');
        $out = array();
        if ($n >= 100) $out[] = $hundreds[(int)($n / 100)];
        $n %= 100;
        if ($n >= 20) {
            $out[] = $tens[(int)($n / 10)];
            $n %= 10;
        } elseif ($n >= 10) {
            $out[] = $teens[$n - 10];
            $n = 0;
        }
        if ($n > 0) $out[] = $feminine && $n < 3 ? ($n === 1 ? 'одна' : 'две') : self::$digits[$n];
        return implode(' ', $out);
    }

    /** Cardinal number 0..99, genitive or dative. */
    private static function cardinalCase($n, $case, $feminine = false)
    {
        $units = array('', $feminine ? 'одной' : 'одного', 'двух', 'трёх', 'четырёх', 'пяти', 'шести', 'семи', 'восьми', 'девяти');
        $teens = array('десяти', 'одиннадцати', 'двенадцати', 'тринадцати', 'четырнадцати', 'пятнадцати', 'шестнадцати', 'семнадцати', 'восемнадцати', 'девятнадцати');
        $tens = array('', '', 'двадцати', 'тридцати', 'сорока́', 'пятидесяти');
        if ($n === 0) return $case === 'dat' ? 'нулю' : 'нуля';
        if ($n >= 10 && $n < 20) return $teens[$n - 10];
        $s = trim($tens[(int)($n / 10)] . ' ' . $units[$n % 10]);
        if ($case !== 'dat') return $s;
        return strtr($s, array('одного' => 'одному', 'двух' => 'двум', 'трёх' => 'трём', 'четырёх' => 'четырём'));
    }

    /** Ordinal number 1..99 or 100..999: gen, dat, prep, neu (nominative neuter), masc (nominative masculine). */
    private static function ordinal($n, $case)
    {
        $units = array('', 'первого', 'второго', 'третьего', 'четвёртого', 'пятого', 'шестого', 'седьмого', 'восьмого', 'девятого');
        $teens = array('десятого', 'одиннадцатого', 'двенадцатого', 'тринадцатого', 'четырнадцатого', 'пятнадцатого', 'шестнадцатого', 'семнадцатого', 'восемнадцатого', 'девятнадцатого');
        $tens = array('', '', 'двадцатого', 'тридцатого', 'сорокового', 'пятидесятого', 'шестидесятого', 'семидесятого', 'восьмидесятого', 'девяностого');
        $hundreds = array('', 'сотого', 'двухсотого', 'трёхсотого', 'четырёхсотого', 'пятисотого', 'шестисотого', 'семисотого', 'восьмисотого', 'девятисотого');
        $head = '';
        if ($n >= 100) {
            $head = $n % 100 ? self::below1000($n - $n % 100, false) . ' ' : '';
            $word = $hundreds[(int)($n / 100)];
            $n %= 100;
        }
        if ($n >= 20) {
            if ($n % 10) $head .= self::below1000($n - $n % 10, false) . ' ';
            $word = $n % 10 ? $units[$n % 10] : $tens[(int)($n / 10)];
        } elseif ($n >= 10) {
            $word = $teens[$n - 10];
        } elseif ($n > 0) {
            $word = $units[$n];
        }
        return $head . self::ordinalEnding($word, $case);
    }

    private static function ordinalEnding($word, $case)
    {
        if ($case === 'gen') return $word;
        if ($word === 'третьего') {
            $forms = array('dat' => 'третьему', 'prep' => 'третьем', 'neu' => 'третье', 'masc' => 'третий');
            return $forms[$case];
        }
        $stem = preg_replace('/ого$/u', '', $word);
        if ($case === 'masc') return $stem . (in_array($stem, array('втор', 'шест', 'седьм', 'восьм', 'сороков'), true) ? 'ой' : 'ый');
        $ends = array('dat' => 'ому', 'prep' => 'ом', 'neu' => 'ое');
        return $stem . $ends[$case];
    }

    /** Year 1000..2999 without the word "year". */
    private static function year($y, $case)
    {
        $rest = $y % 1000;
        if ($rest === 0) return self::ordinalEnding($y < 2000 ? 'тысячного' : 'двухтысячного', $case);
        return ($y < 2000 ? 'тысяча ' : 'две тысячи ') . self::ordinal($rest, $case);
    }

    private static function caseOf($preposition)
    {
        $p = mb_strtolower(trim((string)$preposition), 'UTF-8');
        return isset(self::$cases[$p]) ? self::$cases[$p] : '';
    }

    /** Date in words or null when there is no such day. */
    private static function date($day, $month, $year, $case)
    {
        $year = (int)$year;
        if ($year < 100) $year += 2000;
        if ($year < 1000 || $year > 2999 || !checkdate((int)$month, (int)$day, $year)) return null;
        $months = explode('|', self::MONTHS);
        return self::ordinal((int)$day, $case === '' ? 'neu' : $case) . ' ' . $months[(int)$month - 1] . ' ' . self::year($year, 'gen') . ' года';
    }

    private static function time($h, $m, $s, $case)
    {
        $parts = array(
            array((int)$h, false, array('час', 'часа', 'часов'), array('часа', 'часов'), array('часу', 'часам')),
            array((int)$m, true, array('минута', 'минуты', 'минут'), array('минуты', 'минут'), array('минуте', 'минутам')),
            array((int)$s, true, array('секунда', 'секунды', 'секунд'), array('секунды', 'секунд'), array('секунде', 'секундам')),
        );
        $out = array();
        foreach ($parts as $i => $p) {
            if ($i > 0 && $p[0] === 0) continue;
            $one = $p[0] % 10 === 1 && $p[0] !== 11;
            if ($case === '') {
                $out[] = self::cardinal($p[0], $p[1]) . ' ' . self::plural($p[0], $p[2]);
            } else {
                $forms = $case === 'dat' ? $p[4] : $p[3];
                $out[] = self::cardinalCase($p[0], $case, $p[1]) . ' ' . $forms[$one ? 0 : 1];
            }
        }
        return implode(' ', $out);
    }

    /** Group of digits: as a number, with leading zeros one by one. */
    private static function group($s)
    {
        $zeros = strlen($s) - strlen(ltrim($s, '0'));
        $rest = substr($s, $zeros);
        $out = $zeros ? array_fill(0, $zeros, 'ноль') : array();
        if ($rest !== '') $out[] = self::cardinal($rest);
        return implode(' ', $out);
    }

    private static function groups(array $list, $glue = ' ')
    {
        return implode($glue, array_map(array(__CLASS__, 'group'), $list));
    }

    /** Decimal fraction: "1,25" - "одна целая двадцать пять сотых". */
    public static function decimal($whole, $frac)
    {
        $w = (int)$whole;
        $f = (int)$frac;
        if ($f === 0) return self::cardinal($w);
        if ($frac === '5' && $w > 0) return self::cardinal($w) . ' с половиной';
        $names = array(1 => 'десят', 2 => 'сот', 3 => 'тысячн');
        $n = strlen($frac);
        $head = self::cardinal($w, true) . ' ' . self::plural($w, array('целая', 'целых', 'целых')) . ' ';
        if (!isset($names[$n])) return $head . self::group($frac);
        return $head . self::cardinal($f, true) . ' ' . $names[$n] . self::plural($f, array('ая', 'ых', 'ых'));
    }

    /** Number with a feminine unit; $accusative: "через одну минуту". */
    private static function feminineUnit($num, $stem, $accusative)
    {
        $forms = array($stem . ($accusative ? 'у' : 'а'), $stem . 'ы', $stem);
        if (preg_match('/^(\d+)[.,](\d+)$/', $num, $m) && (int)$m[2] > 0) {
            if ($m[2] === '5' && (int)$m[1] < 2) return ((int)$m[1] ? 'полторы ' : 'пол') . $forms[1];
            return self::decimal($m[1], $m[2]) . ' ' . $forms[1];
        }
        $words = self::cardinal((int)$num, true);
        if ($accusative) $words = preg_replace('/одна$/u', 'одну', $words);
        return $words . ' ' . self::plural((int)$num, $forms);
    }

    /** Runs before the unit rules and the user dictionary. */
    public static function apply($text)
    {
        $b = '(?<![\p{L}\p{N}])';
        $prep = '(?:(' . implode('|', array_keys(self::$cases)) . ')\s+)?';
        $hm = '([01]?\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?(?![\d:])';

        // Phones: +7 900 123-45-67, 8 (900) 123-45-67, 89001234567.
        $text = preg_replace_callback('~(?<![\p{L}\p{N}.,:/+-])(\+?)(\d(?:[ \x{00A0}().-]{0,2}\d){9,14})(?![\p{L}\p{N}]|[.,:-]\d)~u', function ($m) {
            $digits = preg_replace('/\D/', '', $m[2]);
            $plain = $digits === $m[2];
            if ($m[1] === '' && !preg_match($plain ? '/^[78][3-9]\d{9}$/' : '/^[78]\d{10}$/', $digits)) return $m[0];
            if ($m[1] === '' && preg_match('/\d\.\d/', $m[2])) return $m[0];
            $list = preg_split('/\D+/u', $m[2], -1, PREG_SPLIT_NO_EMPTY);
            if (max(array_map('strlen', $list)) > 4) {
                $list = preg_match('/^(\d)(\d{3})(\d{3})(\d\d)(\d\d)$/', $digits, $g) ? array_slice($g, 1) : str_split($digits, 2);
            }
            return ($m[1] !== '' ? 'плюс ' : '') . self::groups($list);
        }, $text);

        // IPv4 with an optional port or mask.
        $text = preg_replace_callback('~(?<![\p{L}\p{N}.])(\d{1,3}(?:\.\d{1,3}){3})(?::(\d{1,5})|/(\d{1,2}))?(?![\p{L}\p{N}]|\.\d)~u', function ($m) {
            $list = explode('.', $m[1]);
            if (max(array_map('intval', $list)) > 255) return $m[0];
            $out = self::groups($list, ' точка ');
            if (!empty($m[2])) $out .= ' порт ' . self::group($m[2]);
            if (isset($m[3]) && $m[3] !== '') $out .= ' маска ' . self::group($m[3]);
            return $out;
        }, $text);

        // ISO date, also with time: 2026-12-31T14:30:00+03:00.
        $text = preg_replace_callback('~' . $b . $prep . '(\d{4})-(\d\d)-(\d\d)(?![\d-])(?:T(?=\d\d:)([\d:]+)(?:\.\d+)?(?:Z|[+-]\d\d:?\d\d)?)?~ui', function ($m) {
            $date = self::date($m[4], $m[3], $m[2], self::caseOf($m[1]));
            if ($date === null) return $m[0];
            return ($m[1] !== '' ? $m[1] . ' ' : '') . $date . (isset($m[5]) ? ', ' . $m[5] : '');
        }, $text);

        // 31.12.2026, 31/12/2026, 31-12-2026, 31.12.26.
        $text = preg_replace_callback('~(?<![\p{L}\p{N}.,/-])' . $prep . '(\d{1,2})([./-])(\d{1,2})\3(\d{4}|\d\d)(?![\p{L}\p{N}]|[./-]\d)(?:\s*(?:года|г\.?)(?![\p{L}\p{N}]))?(\s+(?=\d{1,2}:\d\d))?~ui', function ($m) {
            if (strlen($m[5]) === 2 && (strlen($m[2]) < 2 || strlen($m[4]) < 2)) return $m[0];
            $date = self::date($m[2], $m[4], $m[5], self::caseOf($m[1]));
            return $date === null ? $m[0] : ($m[1] !== '' ? $m[1] . ' ' : '') . $date . (isset($m[6]) ? ', ' : '');
        }, $text);

        // 1 января, 1 января 2026 года.
        $text = preg_replace_callback('~' . $b . $prep . '(\d{1,2})\s+(' . self::MONTHS . ')(?![\p{L}])(?:\s+([12]\d{3})(?![\d.,:])(?:\s*(?:года|г\.?)(?![\p{L}\p{N}]))?)?~ui', function ($m) {
            $day = (int)$m[2];
            if ($day < 1 || $day > 31) return $m[0];
            $case = self::caseOf($m[1]);
            return ($m[1] !== '' ? $m[1] . ' ' : '') . self::ordinal($day, $case === '' ? 'neu' : $case) . ' ' . $m[3]
                . (!empty($m[4]) ? ' ' . self::year((int)$m[4], 'gen') . ' года' : '');
        }, $text);

        // Years: "в 2026 году", "2026 года", "2026 год".
        $text = preg_replace_callback('~(?<![\p{L}\p{N}.,:-])(?:(к|по)\s+)?([12]\d{3})\s+(году|года|год)(?![\p{L}\p{N}])~ui', function ($m) {
            $cases = array('году' => 'prep', 'года' => 'gen', 'год' => 'masc');
            $case = $cases[mb_strtolower($m[3], 'UTF-8')];
            if ($m[1] !== '' && $case === 'prep') $case = 'dat';
            return ($m[1] !== '' ? $m[1] . ' ' : '') . self::year((int)$m[2], $case) . ' ' . $m[3];
        }, $text);

        // Time range, then time.
        $text = preg_replace_callback('~(?<![\p{L}\p{N}:.,+-])(?:с\s+)?([01]?\d|2[0-3]):([0-5]\d)\s*[-–—]\s*([01]?\d|2[0-3]):([0-5]\d)(?![\d:])~ui', function ($m) {
            return 'с ' . self::time($m[1], $m[2], 0, 'gen') . ' до ' . self::time($m[3], $m[4], 0, 'gen');
        }, $text);
        $text = preg_replace_callback('~(?<![\p{L}\p{N}:.,+-])' . $prep . $hm . '~ui', function ($m) {
            return ($m[1] !== '' ? $m[1] . ' ' : '') . self::time($m[2], $m[3], isset($m[4]) ? $m[4] : 0, self::caseOf($m[1]));
        }, $text);

        // Versions: v1.2.3, 1.2.3.
        $text = preg_replace_callback('~(?<![\p{L}\p{N}.,])(верси[яиюей]{1,2}\s+)?(v\s?)?(\d+(?:\.\d+){2,})(?![\p{L}\p{N}]|\.\d)~ui', function ($m) {
            return ($m[1] !== '' ? $m[1] : ($m[2] !== '' ? 'версия ' : '')) . self::groups(explode('.', $m[3]), ' точка ');
        }, $text);

        // Codes like 12-34-56 are not ranges.
        $text = preg_replace_callback('~(?<![\p{L}\p{N}.,-])\d{1,9}(?:-\d{1,9}){2,}(?![\p{L}\p{N}-])~u', function ($m) {
            return self::groups(explode('-', $m[0]));
        }, $text);

        // 11 000 -> 11000.
        $text = preg_replace_callback('~(?<![\p{L}\p{N}.,])[1-9]\d{0,2}(?:[ \x{00A0}\x{202F}]\d{3})+(?!\d)~u', function ($m) {
            return preg_replace('/\D+/u', '', $m[0]);
        }, $text);

        // Seconds and minutes. A lone "с" is often a preposition: only at the end of a phrase or before a mark.
        $text = preg_replace_callback('~' . $b . '((?:через|за|спустя)\s+)?(?<![\d.,])(\d+(?:[.,]\d+)?)\s*(сек|мин|с(?=\s*(?:[.,!?;:)]|$)))(?![\p{L}\p{N}/])(\.(?=\s*[\p{Ll},]))?~u', function ($m) {
            return $m[1] . self::feminineUnit($m[2], $m[3] === 'мин' ? 'минут' : 'секунд', $m[1] !== '');
        }, $text);

        // Leading zeros: 007.
        return preg_replace_callback('~(?<![\p{L}\p{N}.,:/-])0\d+(?![\p{L}\p{N}]|[.,:/-]\d)~u', function ($m) {
            return self::group($m[0]);
        }, $text);
    }
}
