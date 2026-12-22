<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;

/**
 * cms-ai.target-keys: withdraws the site keys of one run that is over (RunTargets::revoke). A site that does not answer is asked
 * again after a growing pause (requeue: no worker is held, no attempt is spent) until the key's own time ends.
 */
final class TargetKeysJobHandler extends AbstractJobHandler
{
    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $reporter->setStage('keys', 'Отзыв ключей сайта');
        $next = RunTargets::revoke((int)($context->getPayload()['run'] ?? 0));
        if ($next !== null) {
            $context->requestRequeue($next);
        }
    }
}
