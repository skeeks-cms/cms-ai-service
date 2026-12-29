<?php
/** A reporter of a job that says nothing: the suites look at the runs. */

declare(strict_types=1);

final class SilentReporter implements skeeks\cms\job\contracts\JobReporterInterface
{
    public function setStage(string $stage, ?string $message = null): void {}
    public function setTotal(?int $total): void {}
    public function advance(int $by = 1): void {}
    public function countSuccess(int $by = 1): void {}
    public function countWarning(int $by = 1): void {}
    public function countError(int $by = 1): void {}
    public function countSkipped(int $by = 1): void {}
    public function info(string $message, array $context = []): void {}
    public function warning(string $message, array $context = []): void {}
    public function error(string $message, array $context = []): void {}
    public function itemError(string $itemType, $itemId, string $message, array $row = []): void {}
    public function heartbeat(): void {}
    public function isCancelled(): bool { return false; }
    public function addArtifact(string $type, string $path, array $options = []): skeeks\cms\job\models\CmsJobRunArtifact { throw new LogicException('Not here.'); }
    public function setResult(array $result): void {}
}
