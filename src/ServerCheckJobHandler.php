<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;

/** cms-ai.servers: how the executors are (ServerCheck) and what the gateway of models has counted (Gateway), every five minutes, lane `maintenance`. A server that does not answer is not a failure of the job. */
final class ServerCheckJobHandler extends AbstractJobHandler
{
    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $reporter->setStage('servers', 'Проверка серверов SkeekS AI');
        $states = ServerCheck::run();
        $reporter->countSuccess(count($states));
        $reporter->setResult(['servers' => $states] + (Gateway::configured() ? ['gateways' => Gateway::sync()] : []));
    }
}
