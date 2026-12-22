<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\models;

use yii\base\NotSupportedException;

/**
 * A record the standard lists and cards read, never write: balances and the journal change only through
 * skeeks\cms\ai\service\UnitAccount (the account lock, the idempotency key, the balance after the entry).
 */
trait ReadOnlyUnitRecord
{
    public function beforeSave($insert)
    {
        throw new NotSupportedException('Счёт и журнал юнитов меняются только через UnitAccount.');
    }

    public function beforeDelete()
    {
        throw new NotSupportedException('Счёт и журнал юнитов не удаляются.');
    }
}
