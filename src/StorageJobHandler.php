<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;

/**
 * cms-ai.storage: the daily reconciliation of SkeekS AI storage (StorageSync) — the pointer of project files against
 * the executor's folders, the store's cleanup by the list of live keys, expired screenshots, usage and archived drafts.
 * Scheduled once a day by cmsAgent (system schedule `cms-ai.storage`), lane `maintenance`, one at a time for the
 * installation. What differed and what was removed goes to the run's journal.
 */
final class StorageJobHandler extends AbstractJobHandler
{
    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $reporter->setStage('storage', 'Сверка хранения SkeekS AI');
        $summary = StorageSync::run(static function (string $level, string $message, array $data) use ($reporter): void {
            $level === 'warning' ? $reporter->warning($message, $data) : $reporter->info($message, $data);
            if ($level === 'warning') {
                $reporter->countWarning();
            }
        }, static fn() => $reporter->heartbeat());
        $reporter->countSuccess($summary['projects']);
        $reporter->setResult($summary);
    }
}
