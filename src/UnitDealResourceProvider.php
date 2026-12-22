<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\deal\DealResource;
use skeeks\cms\deal\DealResourceProviderInterface;
use skeeks\cms\models\CmsDeal;
use yii\base\BaseObject;
use yii\base\UserException;
use yii\db\Query;

/**
 * The unit account of SkeekS AI as a resource of its service («Сделка как услуга», skeeks/cms DealAccess; registered
 * as `skeeks_ai_units` in dealAccess.resourceProviders by the package config). The link is the account's own
 * cms_deal_id (one service — one account); the card link is the journal tab of the service. The account never moves
 * to another service: its journal and its term are those of this service (platform-plan crm/ai-units.md, 5.1).
 */
final class UnitDealResourceProvider extends BaseObject implements DealResourceProviderInterface
{
    public function label(): string
    {
        return 'Юниты SkeekS AI';
    }

    public function findByDeal(CmsDeal $deal): array
    {
        $account = UnitCrm::account((int)$deal->id);
        return $account ? [$this->resource($account)] : [];
    }

    public function findOne(int $id): ?DealResource
    {
        if (!UnitCrm::ready()) {
            return null;
        }
        $account = (new Query())->from(UnitAccount::ACCOUNT)->where(['id' => $id])->one();
        return $account ? $this->resource($account) : null;
    }

    public function move(int $id, CmsDeal $toDeal): void
    {
        throw new UserException('Счёт юнитов SkeekS AI не переносится в другую услугу: его остаток и журнал относятся к сроку этой услуги. '
            . 'Подключите SkeekS AI в новой услуге и привяжите к ней проекты.');
    }

    private function resource(array $account): DealResource
    {
        return new DealResource([
            'id' => (int)$account['id'],
            'title' => 'Счёт юнитов №' . (int)$account['id'],
            'status' => 'остаток ' . UnitCrm::units((int)$account['balance']) . ', срок ' . UnitCrm::termText(UnitAccount::termEnd($account)),
            'dealId' => (int)$account['cms_deal_id'],
            'url' => [UnitCrm::DEAL_ROUTE . '/' . UnitCrmActions::JOURNAL, 'pk' => (int)$account['cms_deal_id']],
            'clientUrl' => null,
            // skeeks/cms offers no move for such a resource; an older core has no such property and is refused by move().
        ] + (property_exists(DealResource::class, 'isMovable') ? ['isMovable' => false] : []));
    }
}
