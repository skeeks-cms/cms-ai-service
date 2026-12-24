<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\models;

use skeeks\cms\models\CmsUser;
use skeeks\cms\query\CmsActiveQuery;

/** Trial accesses by their state and by the person. */
class AiClientInviteQuery extends CmsActiveQuery
{
    public const ACTING = 'acting';
    public const ENDED = 'ended';
    public const REMOVED = 'removed';

    /** @return array state => label */
    public static function states(): array
    {
        return [self::ACTING => 'Действуют', self::ENDED => 'Срок закончился', self::REMOVED => 'Убраны'];
    }

    public function state(string $state): self
    {
        $table = $this->getPrimaryTableName();
        return match ($state) {
            self::ACTING => $this->andWhere([$table . '.current' => 1])->andWhere(['or', [$table . '.until_at' => null], ['>=', $table . '.until_at', time()]]),
            self::ENDED => $this->andWhere([$table . '.current' => 1])->andWhere(['<', $table . '.until_at', time()]),
            self::REMOVED => $this->andWhere([$table . '.current' => null]),
            default => $this->andWhere([$table . '.current' => 1]),
        };
    }

    /** By the person, as the search of the CRM itself, and by the note. */
    public function search($word = '')
    {
        $word = trim((string)$word);
        $table = $this->getPrimaryTableName();
        return $word === '' ? $this : $this->andWhere(['or', ['like', $table . '.note', $word], [$table . '.user_id' => CmsUser::find()->search($word)->select(CmsUser::tableName() . '.id')]]);
    }
}
