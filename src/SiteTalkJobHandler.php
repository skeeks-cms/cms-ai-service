<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;

/**
 * cms-ai.site-talk, every ten minutes: talks with guests of skeeks-site.ru older than a day are removed (SiteTalk::sweep), and the free days of the sites begin whose link has
 * reached the messenger or the mail server (SiteHandoverTerm::settle); after that — bills, notices of terms and the sites that were paid for (SiteLife::sweep).
 */
final class SiteTalkJobHandler extends AbstractJobHandler
{
    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $removed = SiteTalk::sweep();
        $reporter->countSuccess($removed);
        $reporter->setResult(['removed' => $removed, 'terms' => SiteHandoverTerm::settle()] + SiteLife::sweep());
    }
}
