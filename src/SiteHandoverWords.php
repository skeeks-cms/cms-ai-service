<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * What the client is told when his site is ready, and for how long it is free: the one place of both (docs/site-order.md, «Передать клиенту»). The employee sees the text before it goes
 * and may change it. No word of who or what has made the site.
 */
final class SiteHandoverWords
{
    public const TITLE = 'Ваш сайт готов';
    public const BUTTON = 'Открыть сайт';

    public static function text(): string
    {
        return "Здравствуйте! Ваш сайт готов, посмотрите." . (($trial = self::trial()) === '' ? '' : "\n\n" . $trial) . "\n\nЕсли захочется что-то поправить, просто напишите в ответ.";
    }

    /**
     * The sentence about the free days, '' — nothing is said. From when they are counted is not decided yet, and the service of the site has no term of its own
     * (cms-hosting, SiteProvisionService::createSiteDeal()): a date named here would not be true.
     */
    private static function trial(): string
    {
        return '';
    }
}
