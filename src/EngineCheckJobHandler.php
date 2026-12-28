<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;

/** cms-ai.limits: what is left of the connections (EngineCheck), every quarter of an hour, lane `maintenance`. A connection that did not answer is not a failure of the job. */
final class EngineCheckJobHandler extends AbstractJobHandler
{
    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $reporter->setStage('limits', 'Проверка лимитов подключений');
        $states = EngineCheck::run();
        ClientSpend::tell();
        $reporter->countSuccess(count($states));
        $reporter->setResult(['connections' => $states]);
    }
}
