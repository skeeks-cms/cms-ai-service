<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * Whose data the caller works with (platform-plan crm/ai-client.md, section 4; step К1-1): the studio or one SkeekS AI service
 * (cms_deal) of a client. Projects, chats and runs keep it in `space_deal_id`, NULL — the studio.
 *
 * The space is a decision of the entry point, never of the data that came with a request. Nobody entered one — it is the studio,
 * so every former entry (the window in the administration, REST tools, jobs) works as before and never sees a client's row. The
 * client's entry calls Clients::open(), which checks the profile; the executor's bridge gets the space of the run its link key
 * opens (RunCredentials::linkedRun). A space entered is no right yet: AiAccess::ensure() asks for it on every operation.
 *
 * A job has no space of its own: what it does with a run follows from the run (Space::of).
 */
final class Space
{
    /** The personal profile of a person who has no service yet: nothing is stored under it (Gifts makes the service). */
    public const PERSONAL = 0;

    private static ?int $current = null;

    /** The number of the client's service, PERSONAL, or null — the studio. */
    public static function current(): ?int
    {
        return self::$current;
    }

    public static function isClient(): bool
    {
        return self::$current !== null;
    }

    /** @internal Clients::open() and the bridge; it checks nothing. */
    public static function enter(?int $deal): void
    {
        self::$current = $deal;
    }

    /** The space of a project, a chat or a run. */
    public static function of(?array $row): ?int
    {
        return isset($row['space_deal_id']) ? (int)$row['space_deal_id'] : null;
    }
}
