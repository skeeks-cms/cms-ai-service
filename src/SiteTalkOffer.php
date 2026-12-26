<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * May «Создать сайт» be offered (docs/site-talk.md, «Когда можно создать»): it is clear what the site is about, and there is at least one thing to put on it — a service,
 * goods, a work, a fact of the person's own. Names of sections are no such thing. The program tells it, not the assistant.
 */
final class SiteTalkOffer
{
    private const MATTER = ['content.services', 'content.goods', 'content.program', 'content.works', 'content.experience', 'content.skills', 'content.education', 'content.facts'];
    /** Words any site has: «О компании и услугах» says nothing. */
    private const EMPTY = '/^(о|об|и|в|на|для|с|из|у|нас|мы|вы|наш\p{L}*|сво\p{L}*|мо[йяеи]|разн\p{L}*|друг\p{L}*|все|всё|нужен|нужна|нужно|хочу|хотим|сделать|создать|новый|хороший|красивый|современный|простой|интернет|сайт\p{L}*|страниц\p{L}*|раздел\p{L}*|компани\p{L}*|фирм\p{L}*|организаци\p{L}*|предприяти\p{L}*|бизнес\p{L}*|дел[оае]|проект\p{L}*|услуг\p{L}*|товар\p{L}*|продукци\p{L}*|цен[аы]|прайс\p{L}*|каталог\p{L}*|контакт\p{L}*|главн\p{L}*|информаци\p{L}*|описани\p{L}*|преимуществ\p{L}*|отзыв\p{L}*|новост\p{L}*|блог\p{L}*|галере\p{L}*|портфолио|фото\p{L}*|работ[аы]|визитк\p{L}*|лендинг\p{L}*)$/ui';

    /** @return array{can:bool,gap:string} gap — in a few words what is not there yet, '' — nothing */
    public static function of(array $brief): array
    {
        $value = static fn(string $field) => ($brief['fields'][$field]['from'] ?? null) === 'said' ? $brief['fields'][$field]['v'] : null;
        $told = static fn($text): bool => is_string($text) && self::says($text);
        $about = $told($value('about.what')) || ($brief['kind'] !== null && $brief['kind'] !== SiteKinds::OTHER && $told($value('about.name')));
        $matter = $told($value('content.date'));
        foreach (self::MATTER as $field) {
            foreach (is_array($value($field)) ? $value($field) : [] as $item) {
                $matter = $matter || $told(implode(' ', array_filter([$item['title'] ?? '', $item['text'] ?? ''], 'is_string')));
            }
        }
        // What it is for the assistant has said: here only what.
        $missing = array_map(static fn(array $m): string => array_intersect($m['fields'], array_keys(SiteContacts::TYPES)) ? 'телефон или почта' : trim((string)preg_split('/[:,]/u', $m['why'])[0]), SiteTalkRules::missing($brief));
        $gap = implode(', ', array_slice($missing, 0, 2)) . (count($missing) > 2 ? ' и ещё ' . (count($missing) - 2) : '');
        return ['can' => $about && $matter, 'gap' => $gap];
    }

    /** Is there a word that is not of any site at all. */
    public static function says(string $text): bool
    {
        preg_match_all('/[\p{L}\d]+/u', $text, $m);
        return (bool)array_filter($m[0], static fn(string $w): bool => !preg_match(self::EMPTY, $w));
    }
}
