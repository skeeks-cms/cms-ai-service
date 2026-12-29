<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;

/**
 * cms-ai.units: the scheduled pass over unit accounts of SkeekS AI services (UnitMaintenance) — the burn of terms that
 * are over and the warnings of the low balance and the end of the term. Scheduled by cmsAgent (system schedule
 * `cms-ai.units`), lane `maintenance`, one at a time for the installation. What was burnt, what waits for a working
 * run and who was warned goes to the run's journal.
 */
final class UnitJobHandler extends AbstractJobHandler
{
    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $reporter->setStage('units', 'Сгорание и предупреждения юнитов SkeekS AI');
        if (!UnitCrm::ready()) {
            $reporter->setResult(['skipped' => 'Таблиц счетов юнитов нет: миграции не применены.']);
            return;
        }
        $summary = UnitMaintenance::run(null, static function (string $level, string $message, array $data) use ($reporter): void {
            $level === 'warning' ? $reporter->warning($message, $data) : $reporter->info($message, $data);
            if ($level === 'warning') {
                $reporter->countWarning();
            }
        });
        // Chats and files of services whose term is over (ClientCleanup): off until the project switches it on.
        $summary['cleanup'] = ClientCleanup::run(null, static function (string $level, string $message, array $data) use ($reporter): void {
            $level === 'warning' ? $reporter->warning($message, $data) : $reporter->info($message, $data);
        });
        $reporter->countSuccess($summary['burned'] + $summary['warned']);
        $reporter->setResult($summary);
    }
}
