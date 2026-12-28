<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * Whether a reply of the assistant is a sensible word in this very talk (docs/site-talk.md, «Правда и порядок»): it does not say it has seen a site nobody has opened, does not ask for a
 * telephone before it knows the matter, does not put the same question twice running. What it is told is in SiteTalkRules, here it is checked.
 */
final class SiteTalkSense
{
    private const SITE = '(сайт|стил|ссылк|цвет|страниц|оформлен|дизайн|пример|образец|образц)\p{L}*';
    private const SEEN = '(вижу|видно|видел\p{L}*|увидел\p{L}*|посмотрел\p{L}*|посмотрели|просмотрел\p{L}*|изучил\p{L}*|открыл\p{L}*|заглянул\p{L}*|заш[её]л|зашла|ознакомил\p{L}*|разглядел\p{L}*|рассмотрел\p{L}*|заметил\p{L}*)';
    private const SOON = '(открываю|открою|смотрю|посмотрю|гляну|загляну|изучу|зайду|захожу)';
    private const CONTACT = '/(оставьте|напишите|укажите|подскажите|пришлите|дайте)[\s,][^.!?]{0,30}(телефон|почт|номер|мессенджер|контакт)|((как|куда|где|по\s+как\p{L}+|с\s+кем)\s[^.!?]{0,60}(с\s+вами\s+(\p{L}+\s+)?связ|связываться|связаться|вам\s+(ответить|написать|позвонить|перезвонить))|(нужен|нужны|ваш\p{L}*)\s[^.!?]{0,30}(телефон|почт|номер|мессенджер|контакт)|телефон,?\s+(или\s+)?(почт|мессенджер))[^.!?]*\?/ui';

    /** Too early for his telephone: the matter and the look are not clear yet. Seven messages are enough of waiting; he has said that is all — it is time. */
    public static function early(array $talk): bool
    {
        $brief = $talk['brief'];
        $asked = static fn(string ...$fields): bool => (bool)array_filter($fields, static fn(string $f): bool => isset($brief['fields'][$f]) || ($talk['asks'][$f] ?? 0) > 0);
        $clear = isset($brief['fields']['about.what']) && (SiteTalkRules::told($brief) || ($talk['asks']['content.facts'] ?? 0) > 0 || in_array('own', $talk['topics'] ?? [], true)) && (in_array('look', $talk['topics'] ?? [], true) || $asked('look.colors', 'look.mood', 'look.tone', 'look.moves', 'look.avoid', 'logo'));
        return !$brief['decide'] && !$clear && count(array_filter($talk['messages'], static fn(array $m): bool => $m['role'] === 'user')) < 7;
    }

    public static function asksContact(string $reply, array $ask): bool
    {
        return array_intersect($ask, array_keys(SiteContacts::TYPES)) || preg_match(self::CONTACT, $reply);
    }

    /**
     * What is wrong with the reply, in words for the model. $begins — a site is opened with this very answer.
     * @return string[]
     */
    public static function troubles(array $talk, string $reply, array $ask, bool $begins): array
    {
        $soft = [];
        $seen = (bool)array_filter($talk['samples'], static fn(array $s): bool => $s['state'] === 'done');
        $going = $begins || SiteTalkLooks::looking($talk);
        $words = self::words($talk);
        // Whose the site is, the program asks after this very reply.
        $unclear = SiteTalkOwn::unclear($talk, (string)end($words));
        // Of his own site that is being opened the program speaks (SiteTalkOwn::wait).
        $told = SiteTalkOwn::wanted($talk, (string)end($words)) || SiteTalkOwn::wait($talk, false) !== '';
        // «Не вижу», «ещё не посмотрел» is the truth.
        $said = (string)preg_replace('/(?<!\p{L})(ещё|еще|пока)?\s*не\s+(могу\s+|смогу\s+|успел\p{L}*\s+)?\p{L}+/ui', '', $reply);
        $near = static fn(string $word): bool => (bool)preg_match('/(?<!\p{L})' . $word . '(?!\p{L})[^.!?]{0,70}' . self::SITE . '|' . self::SITE . '[^.!?]{0,50}(?<!\p{L})' . $word . '(?!\p{L})/ui', $said);
        if (!$seen && $near(self::SEEN)) {
            $soft[] = 'Сайт по ссылке ещё никто не смотрел: не говори, что видишь его, стиль, цвета или ссылку. ' . ($going ? 'Скажи, что программа его сейчас открывает.' : 'Скажи честно, что не видел его, и попроси рассказать словами, что в нём нравится.');
        } elseif (!$going && $near(self::SOON)) {
            $soft[] = 'Сейчас ни один сайт не открывается: не обещай посмотреть.' . ($unclear ? ' Чей он, программа спросит сама.' : (SiteTalkLooks::links(implode("\n", self::words($talk))) ? ' Нужно открыть присланный — назови его адрес в look.' : ''));
        }
        if (!$unclear && !$told && self::asksAboutSite((string)end($words)) && ($talk['samples'] || SiteTalkLooks::links(implode("\n", $words))) && !preg_match('/(?<!\p{L})(' . self::SITE . '|' . self::SEEN . '|' . self::SOON . '|открыва\p{L}*|шрифт\p{L}*|фон\p{L}*|\p{L}*(чёрн|черн|бел|сер|син|красн|зелен|зелён|жёлт|желт|оранж|фиолет|тёмн|темн|светл)(ый|ая|ое|ые|ого|ых|ой))(?!\p{L})/ui', $reply)) {
            $soft[] = 'Человек спросил о сайте, а ты не ответил. ' . ($seen ? 'Ответь по samples.' : 'Скажи, посмотрен ли он.');
        }
        if ($contact = self::asksContact($reply, $ask)) {
            self::early($talk) && $soft[] = 'О связи спрашивать рано: сначала разберись в деле и в том, каким он хочет сайт.';
        }
        $before = null;
        foreach ($talk['messages'] as $m) {
            $m['role'] === 'assistant' && $before = $m;
        }
        // He has said «хватит», and without a contact there is nobody to answer: it is asked again.
        if ($before !== null && (($contact && !$talk['brief']['decide'] && self::asksContact($reply, []) && self::asksContact($before['text'], [])) || self::same($reply, $before['text']))) {
            $soft[] = 'Этот вопрос ты только что задал. Ответь на то, что сказал человек, и спроси о другом или не спрашивай.';
        }
        return $soft;
    }

    /** Does it speak of opening a site: «сейчас посмотрю сайт», «открываю a.ru». */
    public static function opens(string $sentence): bool
    {
        return (bool)preg_match('/(?<!\p{L})' . self::SOON . '(?!\p{L})/ui', $sentence);
    }

    /** Is one of the questions the one put last time. */
    public static function same(string $reply, string $before): bool
    {
        $questions = static function (string $text): array {
            preg_match_all('/[^.!?…]*\?/u', $text, $m);
            return array_values(array_filter(array_map(static function (string $q): array {
                preg_match_all('/\p{L}{3,}/u', str_replace('ё', 'е', mb_strtolower($q)), $w);
                return array_values(array_unique(array_map(static fn(string $one): string => mb_substr($one, 0, 5), $w[0])));
            }, $m[0]), static fn(array $w): bool => count($w) >= 2));
        };
        foreach ($questions($reply) as $new) {
            foreach ($questions($before) as $old) {
                if (count(array_intersect($new, $old)) >= 0.7 * min(count($new), count($old)) && count(array_intersect($new, $old)) >= 2) {
                    return true;
                }
            }
        }
        return false;
    }

    /** «Записано.» at the head of every reply is a stamp, not a talk: the second one running is left out. */
    public static function tidy(string $reply, array $messages): string
    {
        $stamp = '/^\s*(записано|отмечено|принято|ясно|понятно|хорошо|зафиксировано)[.!]\s*/ui';
        foreach (array_reverse($messages) as $m) {
            if ($m['role'] === 'assistant') {
                $rest = (string)preg_replace($stamp, '', $reply);
                return preg_match($stamp, $m['text']) && mb_strlen($rest) > 10 ? mb_strtoupper(mb_substr($rest, 0, 1)) . mb_substr($rest, 1) : $reply;
            }
        }
        return $reply;
    }

    /** Does he speak of a site he has sent: «ты посмотрел?», «какие там цвета?». */
    public static function asksAboutSite(string $last): bool
    {
        return (bool)preg_match('/(?<!\p{L})(посмотр|смотрел|увидел|видел|видишь|видите|откр|глян|изуч|зашел|зашёл)\p{L}*|(стил|цвет|шрифт|оформлен|дизайн)\p{L}*[^.!]{0,40}(сайт|там|него|нём|нем|пример|ссылк)|(там|него|нём|нем|сайт\p{L}*)\s[^.!]{0,20}(стил|цвет|шрифт|оформлен|дизайн)/ui', $last);
    }

    /** @return string[] */
    public static function words(array $talk): array
    {
        return array_values(array_map(static fn(array $m): string => $m['text'], array_filter($talk['messages'], static fn(array $m): bool => $m['role'] === 'user')));
    }
}
