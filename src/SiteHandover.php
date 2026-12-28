<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\communication\models\CmsCommMessage;
use skeeks\cms\communication\send\SendableInterface;
use skeeks\cms\communication\send\SendContext;
use skeeks\cms\communication\send\SendException;
use skeeks\cms\communication\send\SendWindowInterface;
use skeeks\cms\models\CmsLead;

/** The ready site of a deal as the common window «Отправить клиенту» sends it (SiteHandovers). Loaded only with skeeks/cms-communication. */
final class SiteHandover implements SendableInterface, SendWindowInterface
{
    private ?array $asked = null;

    public function __construct(private readonly CmsLead $lead)
    {
    }

    public function getSendTitle(): string
    {
        return SiteHandoverWords::TITLE;
    }

    public function getSendText(): string
    {
        return SiteHandoverWords::text($this->asked()['url'], $this->asked()['free']['until']);
    }

    public function getSendButton(): string
    {
        return SiteHandoverWords::BUTTON;
    }

    public function getSendFiles(): array
    {
        return [];
    }

    public function getSendRecords(): array
    {
        return [$this->lead];
    }

    /** A chat first; an SMS is never sent. */
    public function getSendChannels(): array
    {
        return ['chat', 'email'];
    }

    public function getSendProblem(): ?string
    {
        return $this->asked()['reason'];
    }

    public function getSendNotes(): array
    {
        $state = $this->asked();
        $handed = $state['handed'];
        return array_values(array_filter([!$handed ? '' : ($handed['failed'] ? 'Прошлая передача не удалась: ' : 'Сайт уже передан: ') . SiteHandovers::told($handed) . '.', $state['reason'] === null ? SiteHandoverTerm::note($state['free']) : '']));
    }

    public function getSendByHand(): ?array
    {
        $state = $this->asked();
        $handed = $state['handed'];
        return $state['reason'] !== null || ($handed && !$handed['failed'] && !$handed['unknown']) ? null : ['label' => 'Передал сам', 'url' => SiteHandovers::byHandUrl((int)$this->lead->id), 'confirm' => SiteHandoverTerm::ask($state)];
    }

    public function getSendCopyUrl(): string
    {
        return $this->asked()['url'];
    }

    public function createSendLink(SendContext $context): string
    {
        $problem = $this->getSendProblem() ?? SiteHandovers::hold((int)$this->lead->id) ?? SiteHandoverTerm::mismatch($context->text, $this->asked()['free']['until']);
        if ($problem !== null) {
            // The form of a letter and that of a chat show errors in different places.
            throw new SendException([$context->channel === 'email' ? 'to' : 'sendable' => $problem]);
        }
        return $this->asked()['url'];
    }

    public function afterSend(SendContext $context, CmsCommMessage $message): void
    {
        SiteHandovers::mark((int)$this->lead->id, (int)$context->user->id, (int)$message->id, $this->asked()['free']['until']);
    }

    /** The site is asked once a request. */
    private function asked(): array
    {
        return $this->asked ??= SiteHandovers::state($this->lead, true);
    }
}
