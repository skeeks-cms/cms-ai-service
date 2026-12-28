<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\communication\send\SendableInterface;
use skeeks\cms\communication\send\SendableSourceInterface;
use skeeks\cms\communication\send\SendWindowOnlyInterface;
use skeeks\cms\models\User;
use yii\db\ActiveRecord;

/** Ready sites for «Отправить клиенту»; the number is that of the deal. Whether the employee may write to its client is asked by the window itself (LeadActions, ChatAccess). */
final class SiteHandoverSource implements SendableSourceInterface, SendWindowOnlyInterface
{
    public function title(): string
    {
        return 'Готовый сайт';
    }

    public function find(int $id, User $user): ?SendableInterface
    {
        $lead = SiteHandovers::lead($id, $user);
        return $lead ? new SiteHandover($lead) : null;
    }

    public function suggest(User $user, string $q, ?ActiveRecord $record = null, int $limit = 20): array
    {
        return [];
    }
}
