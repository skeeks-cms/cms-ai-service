<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use yii\web\BadRequestHttpException;

/**
 * The talk that thinks with the person (docs/site-talk.md, «Беседа»): what there is to speak of besides the necessary, ideas of the assistant and what the person has said to them.
 * An idea is only offered while the model says so; it gets into the brief (pages.ideas) when the person has agreed in his own message, and what he has turned down is kept too
 * (pages.refused). Neither is a fact of his: the build takes them as wishes, never as grounds of a section (skeeks-ai-runner, site-plan.mjs — grounds are about, goal, contact, content).
 */
final class SiteTalkIdeas
{
    /** What is worth telling: code => [in words, the field that shows it has been told]. */
    private const TOPICS = [
        'own' => ['чем это отличается от соседних, что здесь своё', 'content.facts'],
        'who' => ['кто приходит и чего опасается до первого обращения', 'about.audience'],
        'process' => ['как всё проходит от первого звонка до конца', null],
        'asked' => ['что спрашивают чаще всего и что на это отвечают', 'content.faq'],
        'story' => ['случай, который запомнился', null],
        'show' => ['что показать: предмет, работы, свои фото', 'photos'],
        'look' => ['настроение сайта или сайт, который нравится', 'look.mood'],
        'avoid' => ['чего на сайте не хочется', 'pages.refused'],
    ];
    private const YES = '/(?<!\p{L})(да|ага|угу|ок|окей|давай\p{L}*|хорошо|отлично|супер|класс|классно|здорово|круто|нравится|понравил\p{L}+|соглас\p{L}+|можно|подходит|бер[её]м|годится|пусть|конечно|именно|точно|интересно|хочу|хотим|добав\p{L}+|сделай\p{L}*|хорошая|отличная|за)(?!\p{L})|👍|🔥/ui';
    private const NO = '/(?<!\p{L})(нет|не\s+(надо|нужн\p{L}+|стоит|хочу|хотим|хочется|нравится|понравил\p{L}+|подходит|будем|наше|то)|лишн\p{L}+|против|убер\p{L}+|без\s+этого|передума\p{L}+|скучн\p{L}+|ни\s+к\s+чему)(?!\p{L})/ui';
    /** «Хватит», said by itself: no model is needed to understand it. */
    private const STOP = '/^\W*((ну|вроде(\s+бы)?|кажется|пожалуй|наверное|думаю|вот|на\s+этом|это|в\s+общем|спасибо)[,\s]+)*(вс[её][,\s]+)?(хватит|достаточно|вс[её]|стоп|решай(те)?\s+сам\p{L}*|на\s+ваше\s+усмотрение|отправляй(те)?|отправляем|пока\s+вс[её]|закончим|заканчиваем|больше\s+(ничего|нечего)(\s+\p{L}+)?)([,\s]+(вопросов|спасибо|остальное\s+\p{L}+(\s+\p{L}+)?))?\W*$/ui';
    private const MAX = 12;

    public static function stopped(string $last): bool
    {
        // «Добавьте. Вроде всё»: the last thing he says is what he means.
        $sentences = SiteTalkSaid::sentences($last);
        return preg_match(self::STOP, $last) || preg_match(self::STOP, (string)end($sentences));
    }

    /** What has not been spoken of yet. @return array<string, string> */
    public static function topics(array $talk): array
    {
        $brief = $talk['brief'];
        $told = static fn(string $field): bool => $field === 'content.facts' ? SiteTalkRules::told($brief) : isset($brief['fields'][$field]);
        $skip = $brief['kind'] === null ? [] : SiteBrief::rules($brief)['skip'];
        return array_map(static fn(array $t): string => $t[0], array_filter(self::TOPICS, static fn(array $t, string $code): bool => !in_array($code, $talk['topics'], true) && ($t[1] === null || (!$told($t[1]) && !in_array($t[1], $skip, true) && ($talk['asks'][$t[1]] ?? 0) < 2)), ARRAY_FILTER_USE_BOTH));
    }

    /** What he has just agreed to and the model has not named as an idea; null — nothing of the kind. */
    public static function unnamed(array $talk, string $last): ?string
    {
        $at = null;
        foreach ($talk['messages'] as $i => $m) {
            $m['role'] === 'assistant' && $at = $i;
        }
        if ($at === null || !SiteTalkSaid::agrees($last) || isset($talk['messages'][$at]['picks']) || isset($talk['messages'][$at]['own']) || array_filter($talk['ideas'], static fn(array $i): bool => ($i['at'] ?? null) === $at)) {
            return null;
        }
        return SiteTalkSaid::proposed($talk['messages'][$at]['text']);
    }

    /** For the model, beside the last words. */
    public static function state(array $talk): array
    {
        $heard = SiteTalkSense::words($talk);
        $states = ['offered' => 'предложена, ответа ещё не было', 'agreed' => 'согласен', 'refused' => 'не хочет, больше не предлагай'];
        $unnamed = self::unnamed($talk, (string)end($heard));
        return ($talk['brief']['decide'] ? [] : ['topics' => self::topics($talk)])
            + ($unnamed !== null ? ['человек согласился' => $unnamed, 'сделай' => 'запиши суть этого в pages.ideas: одна фраза до 12 слов, что будет на сайте, без вводных слов и без «я бы»'] : [])
            + ($talk['ideas'] ? ['ideas' => array_map(static fn(array $i): array => ['n' => $i['n'], 'idea' => $i['idea'], 'ответ человека' => $states[$i['state']]], $talk['ideas'])] : []);
    }

    /**
     * What the person has said to the ideas he has already read. The word of the model is not enough: there has to be his own.
     * @return array{0:array,1:string[]} the brief, words for the model of what is wrong
     */
    public static function answered(array &$talk, array $brief, array $answer, string $last): array
    {
        $soft = [];
        $said = self::word($last);
        foreach (['agreed', 'refused'] as $what) {
            foreach (array_slice(array_filter(is_array($answer[$what] ?? null) ? $answer[$what] : [], 'is_int'), 0, self::MAX) as $n) {
                foreach ($talk['ideas'] as &$idea) {
                    if ($idea['n'] !== $n || $idea['state'] === $what) {
                        continue;
                    }
                    if ($what === 'refused' && SiteTalkSaid::agrees($last)) {
                        continue;
                    }
                    if ($what === 'agreed' && $said !== true && !($said === null && count(array_intersect(self::stems($idea['idea']), self::stems($last))) >= 2)) {
                        $soft[] = 'На идею ' . $n . ' человек не соглашался: не пиши, что она взята.';
                        continue;
                    }
                    if ($what === 'refused' && $said !== false) {
                        // He has not said no: it only waits no longer.
                        continue;
                    }
                    $idea['state'] = $what;
                    $drop = $what === 'agreed' ? 'pages.refused' : 'pages.ideas';
                    $left = array_values(array_diff($brief['fields'][$drop]['v'] ?? [], [$idea['idea']]));
                    [$brief] = SiteBrief::merge($brief, $left ? ['set' => [['field' => $drop, 'value' => $left, 'from' => 'said']]] : ['clear' => [$drop]]);
                    $brief = self::add($brief, $what === 'agreed' ? 'pages.ideas' : 'pages.refused', [$idea['idea']]);
                }
                unset($idea);
            }
        }
        if ($said === true && SiteTalkSaid::agrees($last)) {
            $brief = self::taken($talk, $brief);
        }
        return [$brief, $soft];
    }

    /** «Идея хорошая, добавь»: said to the last reply, whether or not the model has named the idea there and heard the yes. */
    private static function taken(array &$talk, array $brief): array
    {
        $at = null;
        foreach ($talk['messages'] as $i => $m) {
            $m['role'] === 'assistant' && $at = $i;
        }
        if ($at === null || isset($talk['messages'][$at]['picks']) || isset($talk['messages'][$at]['own'])) {
            return $brief;
        }
        $of = array_filter($talk['ideas'], static fn(array $i): bool => ($i['at'] ?? null) === $at);
        // The model has put it into a few words itself, as it was told to (state()): no need of the program's ones.
        $told = count($brief['fields']['pages.ideas']['v'] ?? []) > count($talk['brief']['fields']['pages.ideas']['v'] ?? []);
        $idea = $of || $told ? null : SiteTalkSaid::proposed($talk['messages'][$at]['text']);
        $idea = $idea === null ? null : SiteTalkSaid::gist($idea);
        if ($idea !== null && SiteTalkRules::betrayed($idea, '') === null && count($talk['ideas']) < self::MAX) {
            $talk['ideas'][] = ['n' => count($talk['ideas']) + 1, 'idea' => $idea, 'state' => 'offered', 'at' => $at];
        }
        foreach ($talk['ideas'] as &$one) {
            if (($one['at'] ?? null) === $at && $one['state'] === 'offered') {
                $one['state'] = 'agreed';
                $brief = self::add($brief, 'pages.ideas', [$one['idea']]);
            }
        }
        return $brief;
    }

    /** Ideas of the reply the person is going to read: only those that are really in it. */
    public static function offer(array &$talk, array $answer, string $reply): void
    {
        foreach (array_slice(array_filter(is_array($answer['ideas'] ?? null) ? $answer['ideas'] : [], 'is_string'), 0, 2) as $idea) {
            $idea = SiteTalkSaid::gist(trim((string)preg_replace('/\s+/u', ' ', $idea)));
            $own = self::stems($idea);
            $near = array_filter($talk['ideas'], static fn(array $i): bool => count(array_intersect($own, self::stems($i['idea']))) >= 0.7 * max(1, count($own)));
            if (count($own) < 2 || mb_strlen($idea) > 300 || $near || count($talk['ideas']) >= self::MAX || SiteTalkRules::betrayed($idea, '') !== null || count(array_intersect($own, self::stems($reply))) < 0.4 * count($own)) {
                continue;
            }
            $talk['ideas'][] = ['n' => count($talk['ideas']) + 1, 'idea' => $idea, 'state' => 'offered', 'at' => count($talk['messages'])];
        }
        $topic = $answer['topic'] ?? null;
        is_string($topic) && isset(self::TOPICS[$topic]) && str_contains($reply, '?') && !in_array($topic, $talk['topics'], true) && $talk['topics'][] = $topic;
    }

    /** true — yes, false — no, null — neither; of both the first one said. */
    public static function word(string $last): ?bool
    {
        $yes = preg_match(self::YES, $last, $y, PREG_OFFSET_CAPTURE) ? $y[0][1] : null;
        $no = preg_match(self::NO, $last, $n, PREG_OFFSET_CAPTURE) ? $n[0][1] : null;
        return $yes === null ? ($no === null ? null : false) : ($no === null || $yes < $no);
    }

    /**
     * Lines of the person's own: wishes for the site, what he does not want, questions he is asked with his answers. null — none of it is in his words.
     * $part — something of it was not, and is left out.
     * @param string[] $heard
     */
    public static function own(array $brief, string $field, $value, array $heard, bool &$part = false): ?array
    {
        $said = self::stems(implode(' ', $heard));
        $all = preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower(implode(' ', $heard)), $m) ? array_flip($m[0]) : [];
        // «Да, год»: too short for stems, then every word has to be his.
        $short = static fn(string $text): bool => preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $w) && !array_diff_key(array_flip($w[0]), $all);
        $his = static fn(string $text, float $least): bool => ($own = self::stems($text)) ? count(array_intersect($own, $said)) >= $least * count($own) : $short($text);
        if ($field !== 'content.faq') {
            $given = is_array($value) ? $value : [$value];
            $good = array_values(array_filter($given, static fn($v): bool => is_string($v) && mb_strlen($v) <= 300 && $his($v, 0.6)));
            $part = count($good) < count($given);
            return $good ? self::add($brief, $field, $good)['fields'][$field]['v'] : null;
        }
        try {
            $rows = SiteBrief::value($field, $value);
        } catch (BadRequestHttpException $e) {
            return null;
        }
        // The question may be put by the assistant, the answer is the person's.
        $good = array_filter($rows, static fn(array $r): bool => isset($r['text']) ? $his($r['text'], 0.65) : $his($r['title'], 0.6));
        $part = count($good) < count($rows);
        if (!$good) {
            return null;
        }
        $all = array_column(array_merge($brief['fields'][$field]['v'] ?? [], $good), null, 'title');
        return array_slice(array_values($all), 0, 20);
    }

    /** Words two lines are compared by: endings and «хочу, чтобы» make no difference. @return string[] */
    private static function core(string $line): array
    {
        $all = preg_match_all('/[\p{L}\p{N}]{4,}/u', str_replace('ё', 'е', mb_strtolower($line)), $m) ? $m[0] : [];
        return array_values(array_unique(array_map(static fn(string $w): string => mb_substr($w, 0, 4), array_filter($all, static fn(string $w): bool => !preg_match('/^(хочу|хотим|хотел\p{L}*|чтобы|чтоб|нужно|надо|можно|мочь|могли?|сво\p{L}{1,3}|сами?|этот|этого|такой|такие|сайт\p{L}*|пока|просто|очень|будет)$/u', $w)))));
    }

    /** The same said in another order is the same line: of the two the fuller one stays. */
    public static function add(array $brief, string $field, array $lines): array
    {
        $value = [];
        foreach (array_merge($brief['fields'][$field]['v'] ?? [], $lines) as $line) {
            $own = self::core($line);
            foreach ($value as $i => $old) {
                $of = self::core($old);
                $least = min(count($own), count($of));
                if ($line === $old || ($least >= 2 && count(array_intersect($own, $of)) >= ($least > 2 ? 0.75 : 1) * $least)) {
                    $value[$i] = count($own) > count($of) ? $line : $old;
                    continue 2;
                }
            }
            $value[] = $line;
        }
        $value = array_slice($value, 0, self::MAX);
        return SiteBrief::merge($brief, ['set' => [['field' => $field, 'value' => $value, 'from' => 'said']]])[0];
    }

    /** @return string[] */
    private static function stems(string $text): array
    {
        return preg_match_all('/[\p{L}\p{N}]{4,}/u', str_replace('ё', 'е', mb_strtolower($text)), $m) ? array_values(array_unique(array_map(static fn(string $w): string => mb_substr($w, 0, 5), $m[0]))) : [];
    }

    // ---------- a long talk ----------

    /** The last messages as they are; what is before them — briefly, by steps of ten, so that the part the provider remembers does not change every time. */
    public static function split(array $messages, int $room): int
    {
        $length = static fn(int $from): int => array_sum(array_map(static fn(array $m): int => mb_strlen($m['text']), array_slice($messages, $from)));
        $cut = 0;
        while ($length($cut) > $room && $cut + 10 <= count($messages) - 8) {
            $cut += 10;
        }
        return $cut;
    }

    /** @return string[] what the person has said and what he has been asked; what was written down is in the brief */
    public static function briefly(array $messages): array
    {
        return array_values(array_filter(array_map(static function (array $m): string {
            if ($m['role'] === 'user') {
                return 'Человек: ' . mb_strimwidth($m['text'], 0, 260, '…');
            }
            preg_match_all('/[^.!?…]*\?/u', $m['text'], $asked);
            return $asked[0] ? 'Ты спрашивал: ' . mb_strimwidth(trim(implode(' ', $asked[0])), 0, 200, '…') : '';
        }, $messages)));
    }

    /** What the person has told, for an employee: without «да» and presses of answers; too long for a deal — the fullest messages in their order. */
    public static function words(array $messages, int $room): string
    {
        $options = [];
        $said = [];
        foreach ($messages as $m) {
            if ($m['role'] !== 'user') {
                $options = $m['options'] ?? [];
            } elseif (!in_array(trim($m['text']), $options, true) && preg_match_all('/[\p{L}\p{N}]+/u', $m['text']) > 2) {
                $said[] = $m['text'];
            }
        }
        $kept = [];
        $lengths = array_map('mb_strlen', $said);
        arsort($lengths);
        foreach ($lengths as $i => $length) {
            if ($room >= $length + 2) {
                $kept[$i] = $said[$i];
                $room -= $length + 2;
            }
        }
        ksort($kept);
        return implode("\n\n", $kept) . (count($kept) < count($said) ? "\n\n(Коротких сообщений не вошло: " . (count($said) - count($kept)) . '.)' : '');
    }
}
