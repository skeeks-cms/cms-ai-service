<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\models;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\query\CmsActiveQuery;
use yii\db\Query;

/** The unit journal by the rights of its services (AiUnitAccountQuery::visibleDeals) and by the filters of the lists. */
class AiUnitEntryQuery extends CmsActiveQuery
{
    /** The value of the filters «Проект»: chats without a project. */
    public const NO_SITE = 'none';

    public function forManager($user = null)
    {
        return $this->andWhere([$this->getPrimaryTableName() . '.account_id' => AiUnitAccount::find()->forManager($user)->select(AiUnitAccount::tableName() . '.id')]);
    }

    /** Entries of the services with this condition on cms_deal. */
    public function deals(array $condition)
    {
        $deals = (new Query())->select('id')->from(CmsDeal::tableName())->where($condition);
        return $this->andWhere([$this->getPrimaryTableName() . '.account_id' => (new Query())->select('id')->from(AiUnitAccount::tableName())->where(['cms_deal_id' => $deals])]);
    }

    public function site(string $site)
    {
        // An entry without a project is a chat of its own only when it is spending: a grant has no project at all.
        return $site === self::NO_SITE
            ? $this->andWhere([$this->getPrimaryTableName() . '.site_id' => null, $this->getPrimaryTableName() . '.kind' => ['debit', 'refund']])
            : $this->andWhere([$this->getPrimaryTableName() . '.site_id' => (int)$site]);
    }

    /** The person of the run; for an entry made by hand — who made it. */
    public function person(int $userId)
    {
        $table = $this->getPrimaryTableName();
        return $this->andWhere(['or', [$table . '.user_id' => $userId], ['and', [$table . '.user_id' => null], [$table . '.created_by' => $userId]]]);
    }

    /** By the number of a run or a part of the comment: the search inside one service. */
    public function text(string $word)
    {
        $word = trim($word);
        $table = $this->getPrimaryTableName();
        return $word === '' ? $this : $this->andWhere(['or', ['like', $table . '.comment', $word],
            preg_match('/^(№\s*)?(\d{1,9})$/u', $word, $m) ? [$table . '.run_id' => (int)$m[2]] : '0=1']);
    }

    /** By the service and its client (AiUnitAccountQuery::dealSearch). */
    public function search($word = '')
    {
        $condition = AiUnitAccountQuery::dealSearch((string)$word);
        return $condition === null ? $this : $this->deals($condition);
    }
}
