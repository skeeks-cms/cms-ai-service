<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\models;

use skeeks\cms\ai\service\Projects;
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

    /** A project of SkeekS AI, or NO_SITE — chats without one: no project or a hidden one (Projects). */
    public function project(string $project)
    {
        $table = $this->getPrimaryTableName();
        $hidden = (new Query())->select('id')->from(Projects::TABLE)->where(['<>', 'kind', Projects::PROJECT]);
        // An entry without a project is a chat of its own only when it is spending: a grant has no project at all.
        return $project === self::NO_SITE
            ? $this->andWhere(['and', ['or', [$table . '.ai_project_id' => null], [$table . '.ai_project_id' => $hidden]], [$table . '.kind' => ['debit', 'refund']]])
            : $this->andWhere([$table . '.ai_project_id' => (int)$project]);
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
