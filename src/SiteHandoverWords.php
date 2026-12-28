<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * What the client is told when his site is ready, and for how many days it is free: the one place of both (docs/site-order.md, «Передать клиенту»). The employee sees the text
 * before it goes and may change it. No word of who or what has made the site.
 */
final class SiteHandoverWords
{
    /** The owner, 28.12.2026: counted from the day the link is given to the client (SiteHandoverTerm). The page of the site promises the same number. */
    public const DAYS = 7;
    /** How long before the last day the employee is told (SiteLife), days. */
    public const WARN = 2;
    /** How long a site that is off is kept before the employee may remove it (SiteRemoval), days. The page of the site promises the same number. */
    public const KEEP = 14;
    public const TITLE = 'Ваш сайт готов';
    public const BUTTON = 'Открыть сайт';

    /** Approved by the owner on 28.12.2026, word for word. $until — the last moment of the free days; null — nothing is said of them: the service has a term, a bill or a payment already. */
    public static function text(string $url, ?int $until): string
    {
        return 'Здравствуйте! Ваш сайт готов, посмотрите: ' . $url . '.' . ($until === null ? '' : ' Первые ' . self::DAYS . ' дней он работает бесплатно, до ' . self::day($until) . '.')
            . ' Если захочется что-то поправить, просто напишите в ответ.';
    }

    /** «4 января 2027 года»: always with the year, it is a promise. */
    public static function day(int $until): string
    {
        return UnitAccount::format('j', $until) . ' ' . UnitGate::MONTHS[(int)UnitAccount::format('n', $until)] . ' ' . UnitAccount::format('Y', $until) . ' года';
    }
}
