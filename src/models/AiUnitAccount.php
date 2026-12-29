<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\models;

use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\base\ActiveRecord;
use skeeks\cms\models\CmsDeal;

/**
 * The unit account of a service for the section «SkeekS AI» (read only; operations — UnitAccount, UnitForm).
 *
 * @property int         $id
 * @property int         $cms_deal_id
 * @property int         $balance
 * @property int         $granted
 * @property int|null    $term_started_at
 * @property string|null $tariff
 * @property int|null    $parallel
 * @property int|null    $pictures
 * @property int|null    $storage
 *
 * @property CmsDeal|null $deal
 */
class AiUnitAccount extends ActiveRecord
{
    use ReadOnlyUnitRecord;

    public static function tableName()
    {
        return UnitAccount::ACCOUNT;
    }

    public static function find()
    {
        return new AiUnitAccountQuery(static::class);
    }

    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), [
            'cms_deal_id' => 'Услуга', 'balance' => 'Остаток', 'granted' => 'Начислено в сроке', 'term_started_at' => 'Начало срока',
            'tariff' => 'Тариф', 'warned_at' => 'Предупреждение об остатке', 'expiry_warned_at' => 'Предупреждение о сроке',
        ]);
    }

    /** The idempotency key of the creation is not a column of a list. */
    public function gridAutoColumnsExcluded(): array
    {
        return ['open_key'];
    }

    public function getDeal()
    {
        return $this->hasOne(CmsDeal::class, ['id' => 'cms_deal_id']);
    }

    public function asText()
    {
        return $this->deal ? (string)$this->deal->asText : 'Счёт юнитов №' . $this->id;
    }

    public function getTermEnd(): ?int
    {
        return $this->deal && $this->deal->end_at ? (int)$this->deal->end_at : null;
    }

    /** The tone of the account in lists: danger, warning, '' (UnitCrm::tone). */
    public function getTone(?int $now = null): string
    {
        return UnitCrm::tone((int)$this->balance, (int)$this->granted, $this->getTermEnd(), $now ?? time());
    }

    public function getTariffName(): ?string
    {
        return UnitCrm::tariffName($this->tariff);
    }
}
