<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use yii\db\Query;

/**
 * Numbers of a client's service by its tariff (owner, 29.12.2026): `parallel` — runs at once (ClientQueue), `pictures` — pictures a day (ClientPictures), `storage` — megabytes on the executor's disk (ClientStorage). The service's own
 * (columns of cms_ai_account, the card of the service) stands above the tariff's (the same keys of cmsAi.units.tariffs), that — above the usual one, which is for a
 * service without a tariff, one that is over or switched off, and a person without a service. All people of a company share them, as they share its units.
 */
final class ClientTariff
{
    /** @param array|null $account the row of cms_ai_account; $usual — null: no bound without a tariff */
    public static function number(string $key, ?array $account, ?int $usual, ?int $now = null): ?int
    {
        if ($account === null || !self::works((int)$account['cms_deal_id'], $now ?? time())) {
            return $usual;
        }
        if ((int)($account[$key] ?? 0) > 0) {
            return (int)$account[$key];
        }
        return UnitCrm::tariffs()[(string)($account['tariff'] ?? '')][$key] ?? $usual;
    }

    public static function account(?int $deal): ?array
    {
        return $deal ? ((new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deal])->one() ?: null) : null;
    }

    private static function works(int $deal, int $now): bool
    {
        $row = (new Query())->from('{{%cms_deal}}')->where(['id' => $deal])->select(['is_active', 'end_at'])->one();
        return $row && (int)$row['is_active'] && ($row['end_at'] === null || (int)$row['end_at'] > $now);
    }
}
