<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * What the person has said is not lost and is not taken for something else (docs/site-talk.md, «Сказанное не теряется»), whatever the model has made of it: words no field has taken are
 * kept as they are (pages.said), a name is a name and not a description, «чтобы читалось легко» is a wish and not a ban, «добавь» after an idea of the assistant is a yes to it.
 */
final class SiteTalkSaid
{
    public const FIELD = 'pages.said';
    private const BAN = '/(?<!\p{L})(не|без|нет|ни|нельзя|против|избега\p{L}*|уб(е|и)р\p{L}*|убра\p{L}*|лишн\p{L}*|слишком|надоел\p{L}*|раздраж\p{L}*|скучн\p{L}*|хватит|никак\p{L}*)(?!\p{L})/ui';
    /** «Идея хорошая», «добавь», «берём», «давай так»: said to what has been proposed, not to a question. */
    private const TAKEN = '/(?<!\p{L})(иде[яюие]\p{L}*|предложени\p{L}*|(добавь|добавьте|бер[её]м|берите|делаем|сделай|сделайте)(\s+(это|е[её]|его|так|пожалуйста))?\s*([.,!;)]|$)|(давай|давайте|оставь|оставьте|пусть)\s+(будет\s+)?так|это\s+(нам\s+|мне\s+)?нравится)/ui';
    private const PROPOSED = '/(?<!\p{L})(я\s+бы|предлож\p{L}+|предлага\p{L}+|стоит|можно|могл[аи]?\s+бы|идея|хорошо\s+бы|покаж(ем|у)|сдела(ем|ю)|вынес(у|ем)|постав(лю|им)|добав(лю|им))(?!\p{L})/ui';
    private const NAMED = '/(?<!\p{L})(назыв\p{L}+|назван\p{L}+|назовите|имя|зовут|бренд\p{L}*|марк[аиу]|вывеск\p{L}*)(?!\p{L})/ui';

    /** @return string[] */
    private static function words(string $text, int $from = 4): array
    {
        return preg_match_all('/[\p{L}\p{N}]{' . $from . ',}/u', str_replace('ё', 'е', mb_strtolower($text)), $m) ? array_values(array_unique(array_map(static fn(string $w): string => mb_substr($w, 0, 5), $m[0]))) : [];
    }

    /** @return string[] sentences; a dot inside an address does not end one */
    public static function sentences(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?…])\s+|\n+/u', $text) ?: []), static fn(string $s): bool => $s !== ''));
    }

    private const ASSENT = '/^(да|ага|угу|ок|окей|ну|это|все|верно|верны|так|правильно|точно|именно|запис\p{L}*|запиш\p{L}*|актуальн\p{L}*|подтвержда\p{L}*|бери\p{L}*|берем|оставля\p{L}*|оставь\p{L}*|хорошо|отлично|супер|и|есть|спасибо|пожалуйста|можно|можешь|можете|данные|сведения|информаци\p{L}*|на|с|сайт\p{L}{0,2}|там|соглас\p{L}*|добавля\p{L}*|добавь\p{L}*|перенос\p{L}*|давай\p{L}*|делай\p{L}*|конечно|нравится|идея|хорошая)$/ui';
    /** Said to the assistant, not about the site: «предлагай», «скажи, что не так». */
    private const ORDER = '/^(\P{L}*(да|ну|и|а|хорошо|тогда|пожалуйста)(?!\p{L}))*\P{L}*(предлаг\p{L}+|предлож\p{L}+|посовет\p{L}+|подскаж\p{L}+|посмотр\p{L}+|скаж\p{L}+|расскаж\p{L}+|объясн\p{L}+|помог\p{L}+|придум\p{L}+|подум\p{L}+|спрашива\p{L}+|спрос\p{L}+|задава\p{L}+|продолжа\p{L}+)(?!\p{L})/ui';

    /** Nothing but a yes: «да, это верно, всё записывай». */
    public static function assent(string $sentence): bool
    {
        return preg_match_all('/\p{L}+/u', str_replace('ё', 'е', mb_strtolower($sentence)), $m) && !array_filter($m[0], static fn(string $w): bool => !preg_match(self::ASSENT, $w));
    }

    /** Parts of his message the brief says nothing of. A question, a yes, a word to the assistant, an address of a site and what is said of any site are nothing to keep. @return string[] */
    public static function unsaid(array $brief, string $last): array
    {
        // «Тёмный» is written down as dark: what the person reads is compared, not the codes.
        $known = self::words(SiteTalkRules::json(array_column($brief['fields'], 'v')) . ' ' . implode(' ', array_filter(array_column(SiteBrief::card($brief), 'value'), 'is_string')), 2);
        $left = [];
        $parts = array_merge([], ...array_map(static fn(string $s): array => array_map(static fn(string $p): string => rtrim($p, ', ') , preg_split('/[,;]?\s+(?:но|зато|однако)\s+/ui', $s) ?: []), self::sentences($last)));
        foreach ($parts as $sentence) {
            if (self::assent($sentence) || preg_match(self::ORDER, $sentence) || !SiteTalkOffer::says($sentence)) {
                continue;
            }
            $sentence = self::capital((string)preg_replace('/^\P{L}*((да|ну|хорошо|ага)(?!\p{L})\P{L}*)+/ui', '', $sentence));
            $own = self::words((string)preg_replace('~(https?://)?[\w.-]+\.\p{L}{2,}\S*~u', ' ', $sentence), 2);
            $new = array_diff($own, $known, ['да', 'нет', 'ну', 'ок', 'это', 'все', 'еще', 'хорош', 'идея', 'добав', 'давай', 'спаси', 'не', 'на', 'и', 'в', 'с', 'у', 'по', 'мы', 'нас', 'есть', 'что', 'как', 'ли', 'нрави', 'хочу', 'хотим']);
            if (count($own) > 1 && count($new) > 0.3 * count($own) && !str_ends_with($sentence, '?')) {
                $left[] = mb_strimwidth($sentence, 0, 300, '…');
            }
        }
        return array_slice($left, 0, 6);
    }

    public static function keep(array $brief, array $lines): array
    {
        return $lines ? SiteTalkIdeas::add($brief, self::FIELD, $lines) : $brief;
    }

    /**
     * Is it a name he has called the thing by: written with a capital in the middle of a sentence, in quotes, in Latin, beside «называемся», or the answer to a question about the name. What
     * he does and where is a description. A name none of his messages has is from his document.
     */
    public static function name(string $name, array $talk): bool
    {
        $heard = [];
        $before = null;
        foreach ($talk['messages'] as $m) {
            if ($m['role'] === 'assistant') {
                $before = $m;
            } else {
                $heard[] = [$m['text'], $before !== null && (in_array('about.name', $before['ask'] ?? [], true) || preg_match(self::NAMED, implode(' ', array_filter(self::sentences($before['text']), static fn(string $s): bool => str_ends_with($s, '?')))))];
            }
        }
        // Where it is, is no name: «… в Зеленограде».
        $parts = preg_match_all('/[\p{L}\p{N}]{2,}/u', (string)preg_replace('/(?<!\p{L})(в|во|на|из|под|около|у)\s+\p{Lu}[\p{L}-]*/u', ' ', $name), $m) ? $m[0] : [];
        $met = false;
        foreach ($heard as [$text, $asked]) {
            foreach (self::sentences($text) as $sentence) {
                foreach ($parts as $part) {
                    if (!preg_match('/(?<![\p{L}\p{N}])' . preg_quote(mb_substr($part, 0, max(3, mb_strlen($part) - 2)), '/') . '[\p{L}\p{N}]*/ui', $sentence, $found, PREG_OFFSET_CAPTURE)) {
                        continue;
                    }
                    $met = true;
                    [$word, $at] = $found[0];
                    $head = substr($sentence, 0, $at);
                    if ($asked || preg_match(self::NAMED, $sentence) || preg_match('/[«"“„\']\s*[^»"”]*$/u', $head) || preg_match('/^[A-Za-z]/', $word)
                        || (preg_match('/^\p{Lu}/u', $word) && (preg_match('/\p{L}/u', $head) || preg_match('/^[\s,]*[—–-]/u', substr($sentence, $at + strlen($word)))))) {
                        return true;
                    }
                }
            }
        }
        return !$met;
    }

    /** What the model calls unwanted and he has said as a wish: his own words of it; [] — it is a ban indeed, or not his words at all. @param string[] $heard @return string[] */
    public static function wishes(string $value, array $heard): array
    {
        $own = self::words($value);
        $wishes = [];
        foreach (preg_split('/[,;.!?…—–\n]+|\s(?:но|а|зато)\s/u', implode("\n", $heard)) ?: [] as $clause) {
            $said = self::words($clause);
            $same = count(array_intersect($said, $own));
            if ($same < 2 && !($same === 1 && count($said) === 1)) {
                continue;
            }
            if ($same < 0.6 * count($said) && $same < 0.6 * count($own)) {
                continue;
            }
            if (preg_match(self::BAN, $clause)) {
                return [];
            }
            $wishes[] = self::capital(trim($clause));
        }
        return array_values(array_unique($wishes));
    }

    private static function capital(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    /** «Новый, современный», «чтобы читалось легко»: what the site should be like and not what should be on it. */
    public static function vague(string $idea): bool
    {
        return count(array_diff(self::words($idea), ['чтобы', 'хочу', 'хотим', 'нужен', 'нужно', 'нужна', 'сайт', 'сайта', 'был', 'была', 'было'])) < 3;
    }

    /**
     * An idea in a few words: without «хорошо», «я бы» and what it is good for. «Выезд — редкая вещь; я бы поставил это заметно, рядом с карманными» → «Выезд: заметно, рядом с карманными».
     */
    public static function gist(string $idea): string
    {
        $text = (string)preg_replace('/^\P{L}*((хорошо|понял[аи]?|понятно|ясно|тогда|да|итак|отлично|ладно|конечно|раз\s+так)(?!\p{L})[\s,.:—–-]*)+/ui', '', trim($idea));
        $would = '/(?<!\p{L})((я|мы)\s+бы(\s+\p{L}+(л|ла|ли)(?!\p{L}))?|предлагаю|предложу|хорошо\s+бы|стоит|можно)(?!\p{L})\s*/ui';
        if ($text === $idea && !preg_match($would, $text) && mb_strlen($text) <= 160) {
            return $idea;
        }
        $subject = preg_match('/^([^—–;:,]{4,60}?)\s+[—–]\s/u', $text, $m) ? $m[1] : '';
        foreach (preg_split('/;\s+|,\s+а\s+(?!не)|(?<=[.!])\s+/u', $text) ?: [] as $clause) {
            if (!preg_match(self::PROPOSED, $clause)) {
                continue;
            }
            $short = preg_match($would, $clause, $w, PREG_OFFSET_CAPTURE) ? substr($clause, $w[0][1] + strlen($w[0][0])) : (string)preg_replace('/(?<!\p{L})(поставлю|поставим|вынесу|вынесем|покажу|сделаю|добавлю|добавим)(?!\p{L})\s*/ui', '', $clause);
            if ($subject !== '' && preg_match('/^(это|его|е[её]|их)(?!\p{L})\s*/ui', $short)) {
                $short = $subject . ': ' . preg_replace('/^(это|его|е[её]|их)(?!\p{L})\s*/ui', '', $short);
            }
            $text = $short;
            break;
        }
        $text = trim((string)preg_replace('/[\s.,;:]+$/u', '', $text));
        while (mb_strlen($text) > 160 && preg_match('/^(.{20,})[,;:—–].*$/us', $text, $m)) {
            $text = rtrim($m[1]);
        }
        return mb_strlen($text) < 12 ? $idea : self::capital($text);
    }

    /** The chief thing a visitor does, as a thing to do: «Главное, чтобы звонили и приносили часы» → «Звонить и приносить часы». */
    public static function deed(string $words): string
    {
        $text = (string)preg_replace('/^\P{L}*((главн\p{L}*(\s+действи\p{L}*)?|самое\s+главное|важно|нужно|надо|хочу|хотим|хотелось\s+бы|чтобы|чтоб)(?!\p{L})[\s,:—–-]*)+/ui', '', trim($words), -1, $stripped);
        if (!$stripped || $text === '') {
            return $words;
        }
        $odd = ['пришли' => 'прийти', 'зашли' => 'зайти', 'нашли' => 'найти', 'дошли' => 'дойти', 'перешли' => 'перейти', 'пришел' => 'прийти', 'зашел' => 'зайти', 'нашел' => 'найти'];
        $many = (bool)preg_match('/[аеёиоуыя]ли(сь)?(?!\p{L})/ui', $text);
        $first = null;
        $text = (string)preg_replace_callback('/\p{L}+/u', static function (array $m) use ($odd, $many, &$first): string {
            $low = str_replace('ё', 'е', mb_strtolower($m[0][0]));
            $to = $odd[$low] ?? (preg_match('/^(\p{L}+[аеиоуыя])ли$/u', $low, $v) ? $v[1] . 'ть' : (preg_match('/^(\p{L}+[аеиоуыя])лись$/u', $low, $v) ? $v[1] . 'ться'
                : (!$many && $first === null && preg_match('/^(\p{L}+[аеиоуыя])ла?$/u', $low, $v) ? $v[1] . 'ть' : (!$many && $first === null && preg_match('/^(\p{L}+[аеиоуыя])л(ся|ась)$/u', $low, $v) ? $v[1] . 'ться' : null))));
            if ($to === null) {
                return $m[0][0];
            }
            $first ??= $m[0][1];
            return $to;
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);
        if ($first === null) {
            return self::capital($text);
        }
        // Who does it is a visitor anyway.
        return self::capital(trim((string)preg_replace('/(?<!\p{L})(нам|мне)\s+/ui', '', substr($text, preg_match_all('/\S+/u', substr($text, 0, $first)) <= 3 ? $first : 0))));
    }

    /** Has he agreed to what the last reply proposes, by a word that is said to a proposal. */
    public static function agrees(string $last): bool
    {
        return preg_match(self::TAKEN, $last) && SiteTalkIdeas::word($last) === true;
    }

    /** The idea of a reply the model has not named as one. */
    public static function proposed(string $reply): ?string
    {
        foreach (self::sentences($reply) as $sentence) {
            if (preg_match(self::PROPOSED, $sentence) && !str_ends_with($sentence, '?') && mb_strlen($sentence) >= 20 && mb_strlen($sentence) <= 300 && !preg_match('/создать\s+сайт|нажм|нажать|отправ|посмотр/ui', $sentence)) {
                return $sentence;
            }
        }
        return null;
    }

    // ---------- «записано» ----------

    private const RECORD = '/(?<!\p{L})(записал\p{L}*|записан\p{L}*|отметил\p{L}*|отмечен\p{L}*|внес(л[аи])?|вн[её]с|внесен\p{L}*|внесён\p{L}*|сохранил\p{L}*|сохран[её]н\p{L}*|взял\p{L}*)(?!\p{L})/ui';
    /** What may be named beside it => where it would be. */
    private const THING = ['назван' => ['about.name'], 'адрес' => ['contact.address'], 'услуг' => ['content.services', 'content.goods'], 'товар' => ['content.goods', 'content.services'], 'график' => ['contact.hours'], 'часы\s+работы' => ['contact.hours'],
        'режим\s+работы' => ['contact.hours'], 'телефон' => ['contact.phone'], 'номер' => ['contact.phone'], 'почт' => ['contact.email'], 'дат[ауы]' => ['content.date'], 'программ' => ['content.program']];

    /** Sentences that say something has been written down and it has not. @return string[] */
    public static function untrue(array $talk, array $brief, string $reply): array
    {
        $read = (bool)array_filter($talk['samples'], static fn(array $s): bool => !empty($s['own']) && $s['state'] === 'done');
        return array_values(array_filter(self::sentences($reply), static function (string $sentence) use ($brief, $read): bool {
            $said = (string)preg_replace('/(?<!\p{L})не\s+\p{L}+/ui', '', $sentence);
            if (str_ends_with($sentence, '?') || !preg_match(self::RECORD, $said)) {
                return false;
            }
            if (!$read && preg_match('/(?<!\p{L})с(о)?\s+(\p{L}+\s+){0,2}сайта/ui', $said)) {
                return true;
            }
            foreach (self::THING as $word => $fields) {
                if (preg_match('/(?<!\p{L})' . $word . '\p{L}*/ui', $said) && !array_filter($fields, static fn(string $f): bool => isset($brief['fields'][$f]['v']))) {
                    return true;
                }
            }
            return false;
        }));
    }

    /** The reply without these sentences; null — nothing worth reading is left. @param string[] $out */
    public static function without(string $reply, array $out): ?string
    {
        $left = trim(implode(' ', array_filter(self::sentences($reply), static fn(string $s): bool => !in_array($s, $out, true))));
        return mb_strlen($left) >= 20 ? $left : null;
    }
}
