<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;

/** cms-ai.site-talk: talks with guests of skeeks-site.ru older than a day are removed (SiteTalk::sweep), every ten minutes. */
final class SiteTalkJobHandler extends AbstractJobHandler
{
    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $removed = SiteTalk::sweep();
        $reporter->countSuccess($removed);
        $reporter->setResult(['removed' => $removed]);
    }
}
