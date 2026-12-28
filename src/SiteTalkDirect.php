<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * What a guest asks of us and not tells of his own thing (docs/site-talk.md, «Прямые вопросы»): what the site costs, when it will be, «сделай сам сейчас», who the assistant is, who makes
 * the site, where his words go. The model is told what is meant (hint), its answer is checked (answered), and when it has none the program has its own (words): a direct question is never
 * left without an answer. And the addresses: the model writes none, whatever it writes is shown only if the program knows it.
 */
final class SiteTalkDirect
{
    public const PRICE = 'price';
    public const TERM = 'term';
    public const NOW = 'now';

    /** Words that may stand in a question about our price or time: any other word, and he may speak of his own — «сколько стоит торт, спрашивают чаще всего». */
    private const ABOUT = '/^(а|и|ну|так|же|то|вот|скажи\p{L}*|подскажи\p{L}*|пожалуйста|интересно|сколько|стоит|стоить|стоимость|цен[аыуе]|ценник|как(ая|ой|ие|ую|ова|ов)?|по|деньгам|времени|врем[яе]|обойд[её]тся|выйдет|почем|это|все|вс[её]|будет|мне|нам|вам|вы|ты|ваш\p{L}*|у|вас|тебя|за|в|на|до|от|с|год|месяц|день|дн(я|ей)|недел\p{L}*|час\p{L}*|минут\p{L}*|надо|нужно|платить|заплатить|оплат\p{L}*|деньги|денег|руб\p{L}*|дорого|дешево|он|она|его|потом|дальше|итого|примерно|сайт\p{L}*|страниц\p{L}*|готов\p{L}*|создан\p{L}*|создад\p{L}*|создай\p{L}*|созда[её]\p{L}*|сдела\p{L}*|дела\p{L}*|собер\p{L}*|собра\p{L}*|пришл\p{L}*|ссылк\p{L}*|успе\p{L}*|займ[её]т|заним\p{L}*|ждать|жд\p{L}*|долго|быстро|когда|срок\p{L}*|получу|получим|увижу|увидим|работ\p{L}*|разработк\p{L}*|услуг\p{L}*|именно|точно|можно|узнать|сам\p{L}*|сейчас|сразу|прямо|немедленно|тогда|давай\p{L}*|начина\p{L}*|начни\p{L}*|запуска\p{L}*|запусти\p{L}*|без|разговоров|вопросов|уже|бы|ли|не|мой|мо[юяе]|его|хочу|скорее|побыстрее)$/ui';

    /** What he asks of us, one thing or two: «сколько стоит и когда будет?». @return string[] */
    public static function kinds(string $last): array
    {
        $flat = str_replace('ё', 'е', mb_strtolower(trim($last)));
        // The question itself: what is told before it is of his own thing.
        $sentences = SiteTalkSaid::sentences($flat);
        $ask = (string)end($sentences);
        preg_match_all('/\p{L}+/u', $ask, $m);
        $odd = array_filter($m[0], static fn(string $w): bool => !preg_match(self::ABOUT, $w));
        $site = preg_match('/(?<!\p{L})сайт/u', $ask);
        // Every word is of us; or it is a question that names the site: «сколько стоит сайт для пекарни?».
        if ($m[0] === [] || preg_match('/спрашива|отвеча\p{L}*|\d{3,}/u', $ask) || ($odd && !($site && str_ends_with($ask, '?')))) {
            return [];
        }
        $question = str_ends_with($ask, '?') || (count($m[0]) <= 5 && preg_match('/(?<!\p{L})(сколько|почем|как\p{L}*|когда)(?!\p{L})/u', $ask));
        if (preg_match('/(?<!\p{L})(сдела(й|йте|ешь|ете)|создай(те)?|собер(и|ите)|начинай(те)?|начни(те)?|запускай(те)?)(?!\p{L})/u', $ask) && preg_match('/(?<!\p{L})(сам|сама|сами|сейчас|сразу|немедленно)(?!\p{L})/u', $ask) && !preg_match('/(?<!\p{L})(сколько|когда|сро|как)/u', $ask)) {
            return [self::NOW];
        }
        $term = '/(?<!\p{L})(когда|срок\p{L}*|за\s+сколько|(сколько|как)\s+(это\s+)?(\p{L}+\s+)?(времени|дней|ждать|долго|быстро)|сколько\s+(это\s+)?займет|долго\s+(ли\s+)?(ждать|делать|делаете))(?!\p{L})/u';
        return !$question ? [] : array_keys(array_filter([self::PRICE => preg_match('/(?<!\p{L})(сколько|цен[аыуе]|ценник|стоит|стоить|стоимость|почем|дорого|платить|заплатить|обойдется)(?!\p{L})/u', (string)preg_replace($term, ' ', $ask)), self::TERM => preg_match($term, $ask)]));
    }

    /** Does he ask where his words go. */
    public static function asksData(string $last): bool
    {
        return (bool)preg_match('/(?<!\p{L})(куда|кому|где|кто|зачем|что\s+с)(?!\p{L})[^.!?]{0,40}(данны|сообщени|переписк|разговор|мо[ию]\s+слова)|(данны|переписк)\p{L}*[^.!?]{0,30}(переда|уход|уйд|отправ|хран|попад)/ui', $last);
    }

    /** Beside his words, for the model: what is meant by them. */
    public static function hint(string $last, string $terms): ?string
    {
        if (SiteTalkRules::asksWho($last) || self::asksData($last)) {
            return 'Кто ты и где сказано о передаче данных, программа скажет сама перед твоим ответом. Об этом не пиши ни слова, адресов не пиши. Ответь на остальное, если оно есть, и верни разговор к сайту одной фразой.';
        }
        $kinds = self::kinds($last);
        $meant = [self::PRICE => 'спрашивает, сколько стоит наш сайт, а не о ценах в его деле', self::TERM => 'спрашивает, когда будет наш сайт, а не о сроках в его деле', self::NOW => 'просит сделать сайт сразу'];
        return $kinds ? 'Он ' . implode(', и ', array_intersect_key($meant, array_flip($kinds))) . '. Начни с ответа: ' . self::words($kinds, $terms) : null;
    }

    /** The program's own answer; true whatever has been told already. */
    public static function words(array $kinds, string $terms): string
    {
        return implode(' ', array_map(static fn(string $kind): string => self::word($kind, $terms), $kinds));
    }

    private static function word(string $kind, string $terms): string
    {
        if ($kind === self::PRICE) {
            $price = array_values(array_filter(SiteTalkSaid::sentences($terms), static fn(string $s): bool => (bool)preg_match('/\d[^.!?]*(₽|руб)/u', $s)));
            return $price[0] ?? 'О цене ответим после заявки.';
        }
        return $kind === self::TERM ? 'Точного срока не назову. Мы создадим сайт и сразу пришлём вам ссылку.' : 'Сам я сайт не делаю: его создаёт студия SkeekS. Нажмёте «Создать сайт», и мы возьмёмся за него.';
    }

    /** Does the reply answer everything he asks of us. */
    public static function answered(array $kinds, string $reply, string $terms): bool
    {
        return !array_filter($kinds, static fn(string $kind): bool => !self::says($kind, $reply, $terms));
    }

    private static function says(string $kind, string $reply, string $terms): bool
    {
        $says = implode(' ', array_filter(SiteTalkSaid::sentences($reply), static fn(string $s): bool => !str_ends_with($s, '?')));
        $flat = static fn(string $t): string => (string)preg_replace('/(?<=\d)[\s\x{A0}\x{202F}](?=\d{3})/u', '', $t);
        if ($kind === self::PRICE) {
            preg_match_all('/\d+(?=\s*(?:₽|руб))/u', $flat(self::word($kind, $terms)), $m);
            return $m[0] ? !array_filter($m[0], static fn(string $n): bool => !str_contains($flat($says), $n)) : (bool)preg_match('/после\s+заявки/ui', $says);
        }
        if ($kind === self::TERM) {
            return (bool)preg_match('/(созда[дс]|сдела|собер|пришл)\p{L}*[^.!?]{0,40}(сайт|ссылк)|(сайт|ссылк)\p{L}*[^.!?]{0,40}(созда[дс]|сдела|пришл)/ui', $says) && preg_match('/(срок|дат[аыу]|точно|как\s+только|сразу|когда)/ui', $says);
        }
        return (bool)preg_match('/студи|SkeekS|создать\s+сайт/ui', $says);
    }

    // ---------- the truth is said once ----------

    private const ME = '/ИИ-?\s?помощник|помощник\p{L}*\s+(студии\s+)?SkeekS|(?<!\p{L})не\s+(живой\s+)?человек|(?<!\p{L})не\s+жив(ой|ая)|искусственн\p{L}+\s+интеллект|(?<!\p{L})я\s+(это\s+)?(\p{L}+\s+)?(бот|программа|нейросеть|модель)(?!\p{L})/ui';
    private const DATA = '/(переда|рассказано|сказано|написано|описано)\p{L}*[^.!?]{0,60}(данны|соглас)|(данны|соглас)\p{L}*[^.!?]{0,60}(переда|рассказано|сказано|написано|описано)/ui';
    private const STUDIO = '/(студи\p{L}*|SkeekS)[^.!?]{0,60}(созда|дела|сдела|собира|собер|вед[её]т|занима)|(созда|дела|сдела|собира|собер|вед[её]т|занима)\p{L}*[^.!?]{0,60}(студи\p{L}*|SkeekS)/ui';
    private const PEOPLE = '/(?<!\p{L})(люд\p{L}*|человек|специалист\p{L}*|дизайнер\p{L}*)(?!\p{L})[^.!?]{0,40}(провер|смотр)|(провер|смотр)\p{L}*[^.!?]{0,40}(?<!\p{L})(люд\p{L}*|человек|специалист\p{L}*|дизайнер\p{L}*)(?!\p{L})/ui';

    /** The program says it itself: what the model has said of the same is left out, and questions stay. */
    private static function rest(string $reply, string ...$same): string
    {
        return trim(implode(' ', array_filter(SiteTalkSaid::sentences($reply), static fn(string $s): bool => str_ends_with($s, '?') ? !preg_match(self::ME, $s) : !array_filter($same, static fn(string $p): bool => (bool)preg_match($p, $s)))));
    }

    /** Asked who he is or where the words go: said by the program, once, with the address. */
    public static function honest(string $reply, string $last, string $consent, ?array $helper): string
    {
        $who = SiteTalkRules::asksWho($last);
        if (!$who && !self::asksData($last)) {
            return $reply;
        }
        return trim(($who ? SiteTalkRules::about($consent, $helper) : SiteTalkRules::data($consent)) . ' ' . self::rest($reply, self::ME, self::DATA));
    }

    /** Asked who makes the site or looks at it: the model's own words if they say what he has asked, else those of the program. */
    public static function maker(string $reply, string $last): string
    {
        if (!SiteTalkRules::asksMaker($last) || !str_contains($last, '?') || !preg_match('/сайт|страниц|провер/ui', $last)) {
            return $reply;
        }
        $who = preg_match('/(?<!\p{L})кто(?!\p{L})|нейросет|(?<!\p{L})ии(?!\p{L})|автомат/ui', $last);
        $said = $who ? preg_match(self::STUDIO, $reply) : preg_match(self::PEOPLE, $reply);
        return $said ? $reply : trim(SiteTalkRules::MAKER . ' ' . self::rest($reply, self::STUDIO, self::PEOPLE));
    }

    private const MAKING = '(?:созда|дела|сдела|собира|собер|собр|верста|разраб|рису)\p{L}*';
    private const HANDS = '(?:люд(?:и|ьми|ей)|человек(?:ом)?|дизайнер\p{L}*|разработчик\p{L}*|верстальщик\p{L}*|программист\p{L}*|специалист\p{L}*|сотрудник\p{L}*|мастера|вручную|руками)';
    private const MACHINE = '(?:нейросет\p{L}*|ИИ|искусственн\p{L}+\s+интеллект\p{L}*|робот\p{L}*|автоматик\p{L}*)';

    /**
     * Sentences that say people make the site, by hand or without a neural network: it is made by the studio with SkeekS AI, people lead the work and check it. Of the site only: what is
     * made by hand in the business of the guest is his own. @return string[]
     */
    public static function byHand(string $reply, string $last): array
    {
        // The site as what is made, not a place: «на сайте люди делают заказ».
        $site = '/(?<!\p{L})(?<!(?:на|из|со|от|об)\s)(?<!(?:в|с|о|у)\s)(?<!(?:для|про)\s)(?<!через\s)(сайты?|страниц[уы])(?!\p{L})/ui';
        $far = '(?:(?!(?:провер|смотр|посмотр|котор|о\s+том|(?<!\p{L})(?:как|про|где|и)(?!\p{L})))[^.!?]){0,45}?';
        $hands = '/(?<!\p{L})(?:' . self::HANDS . '(?!\p{L})' . $far . '(?<!\p{L})' . self::MAKING . '|' . self::MAKING . $far . '(?<!\p{L})' . self::HANDS . '(?!\p{L}))/ui';
        $none = '/(?<!\p{L})(?:без\s+(?:\p{L}+\s+){0,2}' . self::MACHINE . '|(?:не|никак\p{L}+)\s+' . self::MACHINE . '|' . self::MACHINE . '[^.!?,;]{0,25}\sне\s+(?:участв|использ|примен|дела|созда|собира|при\s*ч[её]м)\p{L}*)(?!\p{L})/ui';
        $his = static fn(string $t): bool => (bool)preg_match('/(?<!\p{L})(вы|вас|вам|ваш\p{L}*|\p{L}+(?:ете|ёте|ите))(?!\p{L})/ui', $t);
        $bad = [];
        $near = SiteTalkRules::asksMaker($last) || SiteTalkRules::asksWho($last);
        foreach (SiteTalkSaid::sentences($reply) as $s) {
            $near = $near || preg_match($site, $s);
            foreach (preg_split('/[,;:]\s+|\s[—–-]\s/u', $s) ?: [] as $clause) {
                // «Его соберут люди», «всё делают вручную» after a word of the site; «вы собираете вручную» is of him.
                $ours = preg_match($site, $clause) || ($near && !$his($clause) && preg_match('/(?<!\p{L})(его|вс[её]|это|здесь|тут|у\s+нас|мы)(?!\p{L})/ui', $clause));
                // «Люди делают», and nothing more, to the question who does.
                $bare = SiteTalkRules::asksMaker($last) && preg_match('/^\P{L}*((а|и|да|конечно|только)(?!\p{L})\P{L}*)*' . self::HANDS . '\s+(\p{L}+\s+)?' . self::MAKING . '\P{L}*$/ui', $clause);
                if ($bare || ($ours && preg_match($hands, $clause)) || (($ours || ($near && !$his($s) && !preg_match('/SkeekS|студи|помощник|(?<!\p{L})я(?!\p{L})/ui', $s) && preg_match('/^\P{L}*(без|не|никак\p{L}+|нейросет\p{L}*|ИИ)(?!\p{L})/ui', $clause))) && preg_match($none, $clause))) {
                    $bad[] = $s;
                    break;
                }
            }
            $near = $near && (preg_match($site, $s) || SiteTalkRules::asksMaker($last) || SiteTalkRules::asksWho($last));
        }
        return $bad;
    }

    /** The reply without them; asked who makes the site, the truth takes their place. As it was, if nothing else is in it and he has not asked: then it is no reply at all. */
    public static function made(string $reply, string $last): string
    {
        $bad = self::byHand($reply, $last);
        if (!$bad) {
            return $reply;
        }
        $left = trim(implode(' ', array_filter(SiteTalkSaid::sentences($reply), static fn(string $s): bool => !in_array($s, $bad, true))));
        if (SiteTalkRules::asksMaker($last)) {
            return preg_match(self::STUDIO, $left) ? $left : trim(SiteTalkRules::MAKER . ' ' . self::rest($left, self::PEOPLE));
        }
        return $left !== '' ? $left : $reply;
    }

    /** When the reply cannot be shown as it is: what in it answers him, without its questions. '' — nothing. */
    public static function saved(string $reply, string $last, string $subject, string $terms): string
    {
        $good = array_filter(SiteTalkSaid::sentences($reply), static fn(string $s): bool => !self::asks($s) && !preg_match('/(?<!\p{L})(записал|записан|отметил|отмечен|внес|сохранил|добавил)\p{L}*/ui', $s) && !preg_match('/\p{L}[:,]$/u', $s)
            && SiteTalkRules::betrayed($s, $subject) === null && SiteTalkRules::promised($s, $terms, [], $last) === null && !preg_match('/^\P{L}*(но|а|и|ещё|еще|чтобы)(?!\p{L})[^.!?]{0,60}(нужн|нужен|не\s+хватает)/ui', $s));
        return trim(implode(' ', array_slice(array_values($good), 0, 2)));
    }

    // ---------- he has finished ----------

    /** Does the sentence ask him of something: a question, or «назовите», «расскажите». To press the button is no question. */
    public static function asks(string $sentence): bool
    {
        return str_contains($sentence, '?') || (preg_match('/(?<!\p{L})(назов|расскаж|опиш|подскаж|вспомн|подел|пришл|напиш|перечисл|уточн|скаж|добав|дополн)(и|ите|итесь|ись|ь|ьте|ьтесь|и-ка|ите-ка)(?!\p{L})/ui', $sentence) && !preg_match('/если\s|можно|можете/ui', $sentence));
    }

    /** The reply without what it asks of and what is said to that: «Назовите случай. Такая история убеждает». '' — there was nothing else. */
    public static function closed(string $reply): string
    {
        $left = [];
        $asked = false;
        foreach (SiteTalkSaid::sentences($reply) as $s) {
            if (self::asks($s)) {
                $asked = true;
            } elseif (!$asked || preg_match('/создать\s+сайт|нажм/ui', $s)) {
                $left[] = $s;
            }
        }
        return trim(implode(' ', $left));
    }

    // ---------- addresses ----------

    private const ZONES = 'ru|com|net|org|info|рф|su|site|online|pro|shop|store|io|me|app|dev|ai|by|kz|ua|uz|am|ge|de|fr|it|es|nl|pl|cz|ch|at|uk|us|ca|au|jp|eu|co|tv|cc|biz|club|moscow|studio|design|art|space|website|tech|digital|agency|cafe|house|life|top|xyz|link|click|page|live|онлайн|сайт|рус|москва|дети|орг|ком';

    /** @return string[] every address of the text as it is written there */
    public static function addresses(string $text): array
    {
        preg_match_all('~(?:[a-z][a-z0-9+.-]{1,12}://|www\.)[^\s<>"«»()]+|(?<![\p{L}\p{N}@._-])(?:[\p{L}\p{N}_-]+\.)+(?:' . self::ZONES . '|xn--[a-z0-9-]+)(?![\p{L}\p{N}-])(?::\d+)?(?:[/?#][^\s<>"«»()]*)?~ui', $text, $m);
        return array_map(static fn(string $a): string => rtrim($a, '.,;:!?)»\'…'), $m[0]);
    }

    private static function plain(string $address): string
    {
        return rtrim((string)preg_replace('~^([a-z][a-z0-9+.-]*://)?(www\.)?~i', '', mb_strtolower($address)), '/');
    }

    /** What the program itself knows: the consent, the terms of the site, what he has sent and what has been opened by it. @return array<string, bool> */
    public static function known(array $talk, string $consent, string $terms, array $given = []): array
    {
        $text = [$consent, $terms, ...array_filter($given, 'is_string'), ...array_column(array_filter($talk['messages'], static fn(array $m): bool => $m['role'] === 'user'), 'text')];
        foreach ($talk['samples'] as $s) {
            $text[] = $s['url'] ?? '';
            $text[] = 'https://' . ($s['host'] ?? '');
        }
        $known = [];
        foreach (self::addresses(implode("\n", $text)) as $address) {
            $known[self::plain($address)] = true;
            $known[(string)preg_replace('~[/?#:].*$~s', '', self::plain($address))] = true;
        }
        return $known;
    }

    /**
     * Words of the model without addresses the program does not know, however alike they are: one wrong letter leads a guest to a stranger. In a sentence about the consent the right one
     * is put in its place; any other sentence with such an address is left out. '' — nothing is left.
     */
    public static function clean(string $reply, array $known, string $consent): string
    {
        $strange = static fn(string $text): array => array_filter(self::addresses($text), static fn(string $a): bool => !isset($known[self::plain($a)]));
        if (!$strange($reply)) {
            return $reply;
        }
        $left = [];
        foreach (SiteTalkSaid::sentences($reply) as $s) {
            $bad = $strange($s);
            if ($bad && count($bad) === 1 && $consent !== '' && preg_match('/соглас|данны/ui', $s)) {
                $s = str_replace((string)reset($bad), $consent, $s);
                $bad = [];
            }
            $bad || $left[] = $s;
        }
        return implode(' ', $left);
    }
}
