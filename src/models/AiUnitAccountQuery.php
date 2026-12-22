<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\models;

use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsUser;
use skeeks\cms\query\CmsActiveQuery;
use yii\db\Expression;
use yii\db\Query;

/**
 * Unit accounts by the rights of their services and by what an employee works through. Every condition is an IN over the
 * services, never a join, so one account is one row.
 */
class AiUnitAccountQuery extends CmsActiveQuery
{
    public const ACTING = 'acting';
    public const LOW = 'low';
    public const EXPIRING = 'expiring';
    public const ENDED = 'ended';
    public const DEBT = 'debt';

    /** @return array state => label: the filter «Состояние» and the ready tabs of the section */
    public static function states(): array
    {
        return [self::ACTING => 'Действующие', self::LOW => 'Мало юнитов', self::EXPIRING => 'Скоро закончатся',
            self::ENDED => 'Закончились', self::DEBT => 'С долгом'];
    }

    /** Accounts of the services the employee sees (CmsDealQuery::forManager); nobody signed in sees nothing. */
    public function forManager($user = null)
    {
        $deals = self::visibleDeals($user);
        return $deals === null ? $this->andWhere('0=1') : $this->andWhere([$this->getPrimaryTableName() . '.cms_deal_id' => $deals]);
    }

    /** Ids of the services the employee sees — one rule for the accounts, the journal and its filters. */
    public static function visibleDeals($user = null): ?CmsActiveQuery
    {
        $user ??= \Yii::$app->has('user') && !\Yii::$app->user->isGuest ? \Yii::$app->user->identity : null;
        return $user ? CmsDeal::find()->forManager($user)->select(CmsDeal::tableName() . '.id') : null;
    }

    /** By the service (its number or name) and by its client: the search of companies and people of the CRM itself. */
    public function search($word = '')
    {
        $condition = self::dealSearch((string)$word);
        return $condition === null ? $this
            : $this->andWhere([$this->getPrimaryTableName() . '.cms_deal_id' => (new Query())->select('id')->from(CmsDeal::tableName())->where($condition)]);
    }

    /** The condition on cms_deal a search means, null for an empty one. */
    public static function dealSearch(string $word): ?array
    {
        $word = trim($word);
        if ($word === '') {
            return null;
        }
        $name = ['and'];
        foreach (preg_split('/\s+/u', $word, 5, PREG_SPLIT_NO_EMPTY) as $one) {
            $name[] = ['like', 'name', $one];
        }
        return ['or', $name,
            preg_match('/^(№\s*)?(\d{1,9})$/u', $word, $m) ? ['id' => (int)$m[2]] : '0=1',
            ['cms_company_id' => CmsCompany::find()->search($word)->select(CmsCompany::tableName() . '.id')],
            ['cms_user_id' => CmsUser::find()->search($word)->select(CmsUser::tableName() . '.id')],
        ];
    }

    /**
     * What an employee works through: «действующие» and «закончились» split all accounts, «мало юнитов» and «скоро
     * закончатся» are among the acting ones, a debt is a debt whatever the term. An unknown state gives nothing.
     */
    public function state(string $state, ?int $now = null)
    {
        $now ??= time();
        $table = $this->getPrimaryTableName();
        $acting = ['and', ['is_active' => 1], ['or', ['end_at' => null], ['end_at' => 0], ['>', 'end_at', $now]]];
        $deals = static fn(array $where) => [$table . '.cms_deal_id' => (new Query())->select('id')->from(CmsDeal::tableName())->where($where)];
        switch ($state) {
            case self::ACTING:
                return $this->andWhere($deals($acting));
            case self::ENDED:
                return $this->andWhere($deals(['not', $acting]));
            case self::LOW:
                return $this->andWhere($deals($acting))->andWhere($this->lowCondition($table));
            case self::EXPIRING:
                return $this->andWhere($deals(['and', ['is_active' => 1], ['>', 'end_at', $now], ['<=', 'end_at', $now + UnitCrm::warnDays() * 86400]]));
            case self::DEBT:
                return $this->andWhere(['<', $table . '.balance', 0]);
        }
        return $this->andWhere('0=1');
    }

    /**
     * The order of the list as in «Сайты»: over or in debt first, then ending or low, then the rest; services switched
     * off last. The same rules as UnitCrm::tone. The query is joined with the service as `deal`.
     */
    public function toneOrder(?int $now = null): Expression
    {
        $now ??= time();
        $table = $this->getPrimaryTableName();
        $limit = $now + UnitCrm::warnDays() * 86400;
        return new Expression("CASE WHEN deal.is_active = 0 THEN 3"
            . " WHEN $table.balance < 0 OR (deal.end_at > 0 AND deal.end_at <= $now) THEN 0"
            . " WHEN " . $this->lowCondition($table) . " OR (deal.end_at > $now AND deal.end_at <= $limit) THEN 1"
            . " ELSE 2 END");
    }

    /** UnitCrm::isLow in SQL. */
    private function lowCondition(string $table): Expression
    {
        return new Expression("($table.granted > 0 AND $table.balance * 1000 < $table.granted * " . UnitCrm::warnPermille() . ')');
    }
}
