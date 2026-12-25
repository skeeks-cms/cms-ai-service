<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/** The assistant has no answer for a guest (SiteTalk): cost, engine, answer — the form is opened; busy — the same message again. */
final class TalkDown extends \RuntimeException
{
    public string $reason;

    public function __construct(string $reason)
    {
        parent::__construct($reason);
        $this->reason = $reason;
    }
}
