<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * Contacts of a guest instead of which the model sees marks: «[телефон 1]», «[почта 1]», «[мессенджер 1]» (docs/site-talk.md). The talk and the
 * brief are kept with marks, the real ones are put back for the person himself and for the deal.
 *
 * $marks: mark => [key — what makes two spellings one contact, value — as the person wrote it].
 * An ordinary link (a work, a sample) is not a contact and stays.
 */
final class SiteContacts
{
    public const TYPES = ['contact.phone' => 'телефон', 'contact.email' => 'почта', 'contact.messenger' => 'мессенджер'];
    private const MARK = '/\[(телефон|почта|мессенджер)\s*(\d*)\]/ui';
    private const NUMBER = '(?:ноль|нул[ьяе]й?|один|одна|два|две|три|четыре|пять|шесть|семь|восемь|девять|десять|\p{L}+надцать|двадцать|тридцать|сорок|пятьдесят|шестьдесят|семьдесят|восемьдесят|девяносто|сто|двести|триста|четыреста|пятьсот|шестьсот|семьсот|восемьсот|девятьсот|плюс)';

    /** A message or a line of the brief of the person; a mark written by himself means nothing. */
    public static function hide(string $text, array &$marks): string
    {
        $text = (string)preg_replace(self::MARK, '($1 $2)', $text);
        $put = static function (string $type, string $key, string $value) use (&$marks): string {
            return self::mark($type, $key, $value, $marks);
        };
        // Mail, also said aloud: «ivan собака mail точка ru».
        $text = (string)preg_replace_callback('/[\p{L}\d._%+-]+\s?@\s?[\p{L}\d-]+(?:\.[\p{L}\d-]+)*\.\p{L}{2,}/u', static fn($m) => $put('почта', mb_strtolower(preg_replace('/\s/u', '', $m[0])), preg_replace('/\s/u', '', $m[0])), $text);
        $text = (string)preg_replace_callback('/([A-Za-z\d._-]+)\s*(?:\(?собака\)?|\(at\))\s*([A-Za-z\d-]+)\s*(?:точка|\.)\s*([A-Za-z]{2,}|ру|ком)(?!\p{L})/ui', static function ($m) use ($put) {
            $mail = strtolower($m[1] . '@' . $m[2]) . '.' . strtr(mb_strtolower($m[3]), ['ру' => 'ru', 'ком' => 'com']);
            return $put('почта', $mail, $mail);
        }, $text);
        // Links to a person in a messenger. vk.com is also albums, walls and communities: those are works and samples.
        $name = '[A-Za-z0-9_.+-]*[A-Za-z0-9_]';
        $text = (string)preg_replace_callback('~(?:https?://)?(?:www\.)?(?:(?:t\.me|telegram\.me|wa\.me|vk\.me|m\.me|max\.ru(?:/u)?|(?:api\.)?whatsapp\.com/send\?phone=)/?(' . $name . ')|vk\.(?:com|ru)/(?!(?:album|albums|wall|photo|photos|video|videos|clip|clips|market|topic|doc|docs|app|club|public|event|feed|im|audio|music|services|@)[^A-Za-z]?)(' . $name . '))(?![A-Za-z0-9_.-]*/\w)[/]?(?![\w])~i',
            static fn($m) => $put('мессенджер', strtolower(trim($m[0], '/')), $m[0]), $text);
        $text = (string)preg_replace_callback('/(?<![\p{L}\d_@\/.])@[A-Za-z0-9_.]{2,31}[A-Za-z0-9_](?![\p{L}\d_@])/u', static fn($m) => $put('мессенджер', strtolower($m[0]), $m[0]), $text);
        $text = (string)preg_replace_callback('/((?<!\p{L})(?:телеграмм?|телега|тг|telegram|tg|вотсап|ватсап|вацап|whatsapp|вайбер|viber|макс|max|вк|ник)(?:е|а|у)?\s*[:—–-]?\s*)([A-Za-z][A-Za-z0-9_.]{2,30}[A-Za-z0-9_])(?![\p{L}\d_@\/:])/ui',
            static fn($m) => in_array(strtolower($m[2]), ['telegram', 'whatsapp', 'viber', 'https', 'http', 'web', 'premium', 'business', 'bot'], true) || preg_match('/\.(ru|com|org|net|me|рф)$/i', $m[2]) ? $m[0] : $m[1] . $put('мессенджер', '@' . strtolower($m[2]), $m[2]), $text);
        // Telephones: 11 figures with 7 or 8, 10 with a code, any with «+», a city number 123-45-67. A row of prices is not a telephone.
        $text = (string)preg_replace_callback('/(?<![\p{L}\d\[])(?:\+[ \x{A0}]?)?\(?\d(?:[ \x{A0}().\-–—]{0,3}\d){5,14}(?!\d)/u', static function ($m) use ($put) {
            $digits = (string)preg_replace('/\D/', '', $m[0]);
            if (!self::phone($m[0], $digits)) {
                return $m[0];
            }
            return $put('телефон', strlen($digits) >= 10 ? substr($digits, -10) : $digits, trim($m[0]));
        }, $text);
        // Said in words: what it is the program does not know, but it is not the model's either.
        return (string)preg_replace_callback('/(?<!\p{L})' . self::NUMBER . '(?:[\s,-]+' . self::NUMBER . '){6,}(?!\p{L})/ui', static fn($m) => $put('телефон', mb_strtolower($m[0]), $m[0]), $text);
    }

    private static function phone(string $text, string $digits): bool
    {
        $length = strlen($digits);
        if (str_contains($text, '+')) {
            return $length >= 10 && $length <= 15;
        }
        // Where the first gap is: 8 900 …, 8900 …, 900 …
        $first = strlen((string)preg_replace('/\D/', '', (string)preg_replace('/(?<=\d)[^\d].*$/su', '', ltrim($text, '('))));
        if ($length === 11 && in_array($digits[0], ['7', '8'], true)) {
            return in_array($first, [1, 4, 11], true);
        }
        if ($length === 10 && ($digits[0] === '9' || preg_match('/[()-]/', $text))) {
            return in_array($first, [3, 4, 5, 10], true) && !preg_match('/^\d{4} \d{4}/', $text);
        }
        return (bool)preg_match('/^\d{3}-\d{2}-\d{2}$/', trim($text));
    }

    private static function mark(string $type, string $key, string $value, array &$marks): string
    {
        $count = 0;
        foreach ($marks as $mark => [$was]) {
            if (!str_starts_with($mark, '[' . $type)) {
                continue;
            }
            if ($was === $key) {
                return $mark;
            }
            $count++;
        }
        $mark = '[' . $type . ' ' . ($count + 1) . ']';
        $marks[$mark] = [$key, $value];
        return $mark;
    }

    /** A contact typed into its own line by the person: whatever it looks like, the model gets a mark. */
    public static function line(string $field, string $value, array &$marks): string
    {
        $hidden = self::hide($value, $marks);
        return preg_match(self::MARK, $hidden) ? $hidden : self::mark(self::TYPES[$field], mb_strtolower($value), $value, $marks);
    }

    /** Real ones back; a mark there is not stays, unknown() finds it. */
    public static function show(string $text, array $marks): string
    {
        return strtr($text, array_map(static fn(array $m): string => $m[1], $marks));
    }

    /** The same in every string of a value. */
    public static function showAll($value, array $marks)
    {
        return is_string($value) ? self::show($value, $marks) : (is_array($value) ? array_map(static fn($v) => self::showAll($v, $marks), $value) : $value);
    }

    /** Is there a mark the program has not made: the model has invented it. */
    public static function unknown($value, array $marks): bool
    {
        preg_match_all(self::MARK, is_string($value) ? $value : (string)json_encode($value, JSON_UNESCAPED_UNICODE), $m);
        return (bool)array_diff($m[0], array_keys($marks));
    }

    /** May it be the contact of this field: a mark of its kind and nothing invented around it; a messenger may be by a telephone. */
    public static function fits(string $field, $value, array $marks): bool
    {
        if (!is_string($value) || self::unknown($value, $marks) || !preg_match_all(self::MARK, $value, $m)) {
            return false;
        }
        $types = $field === 'contact.messenger' ? ['мессенджер', 'телефон'] : [self::TYPES[$field]];
        foreach ($m[0] as $i => $mark) {
            if (!in_array(mb_strtolower($m[1][$i]), $types, true) || ($m[1][$i] === 'телефон' && strlen((string)preg_replace('/\D/', '', $marks[$mark][1])) < 6)) {
                return false;
            }
        }
        return (bool)preg_match('/^[\p{L}\s:,;().–—-]{0,60}$/u', (string)preg_replace(self::MARK, '', $value));
    }

    /** The first contact of the kind among the lines of the brief, for the answer of an employee. */
    public static function first(array $brief, string $field, array $marks): string
    {
        $value = $brief['fields'][$field]['v'] ?? null;
        return is_string($value) && preg_match(self::MARK, $value, $m) && isset($marks[$m[0]]) ? $marks[$m[0]][1] : '';
    }
}
