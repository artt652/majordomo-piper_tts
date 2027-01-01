<?php
/**
 * Stress that espeak-ng gets wrong in Russian, set with U+0301 after the vowel.
 * Word list by Simkai (golnet1/majordomo-piper_tts, PR 3), checked against the
 * phonemes of the bundled engine: only what it still reads wrong is here.
 */
class PiperStress
{
    const MARK = "\u{0301}";

    private static $rules = array(
        'сорок' => 'со́рок',
        '(?<=до |от |около |после |более |менее |свыше |к )сорока' => 'сорока́',
        '(?<!вы )установите' => 'установи́те',
        '(?<=ом |ем )году' => 'году́',
        '(?<=на )замке' => 'замке́',
        '(?<=как )дела' => 'дела́',
        'еще' => 'ещё',
    );

    public static function apply($text)
    {
        foreach (self::$rules as $pattern => $word) {
            $text = preg_replace_callback('/(?<![\p{L}\p{M}\p{N}])' . $pattern . '(?![\p{L}\p{M}\p{N}])/ui', function ($m) use ($word) {
                return PiperDictionary::matchCase($m[0], $word);
            }, $text);
        }
        return $text;
    }

    /** Stress marks of the dictionary: "з+амок" and "зАмок" -> "за́мок". */
    public static function fromMarks($s)
    {
        $s = preg_replace('/\+([аеёиоуыэюяАЕЁИОУЫЭЮЯ])/u', '$1' . self::MARK, $s);
        return preg_replace_callback('/(?<=\p{Ll})([АЕЁИОУЫЭЮЯ])(?![\p{Lu}\x{0301}])/u', function ($m) {
            return strtr($m[1], array('А' => 'а', 'Е' => 'е', 'Ё' => 'ё', 'И' => 'и', 'О' => 'о', 'У' => 'у', 'Ы' => 'ы', 'Э' => 'э', 'Ю' => 'ю', 'Я' => 'я')) . self::MARK;
        }, $s);
    }
}
