<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\models;

use skeeks\cms\ai\service\ClientInvites;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\base\ActiveRecord;
use skeeks\cms\models\CmsUser;

/**
 * A trial access of a person (ClientInvites). Its rules are here, not in the form: one access of a person, the limit of people, only an
 * active account that has no service of a company. delete() takes the access back and leaves the row as history.
 *
 * @property int         $id
 * @property int         $user_id
 * @property int|null    $current    1, NULL — taken back
 * @property int|null    $until_at   the last second of the last day, NULL — without a term
 * @property string      $note
 * @property int|null    $created_by
 * @property int         $created_at
 * @property int|null    $removed_by
 * @property int|null    $removed_at
 *
 * @property CmsUser|null $user
 */
class AiClientInvite extends ActiveRecord
{
    public static function tableName()
    {
        return ClientInvites::TABLE;
    }

    public static function find()
    {
        return new AiClientInviteQuery(static::class);
    }

    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), ['user_id' => 'Человек', 'until_at' => 'До какого дня', 'note' => 'Заметка', 'created_by' => 'Кто добавил', 'created_at' => 'Добавлен',
            'removed_by' => 'Кто убрал', 'removed_at' => 'Убран']);
    }

    public function rules()
    {
        return [
            ['user_id', 'required', 'message' => 'Выберите человека.'],
            ['user_id', 'integer'],
            ['until_at', 'filter', 'filter' => static fn($value) => is_numeric($value) && (int)$value > 0 ? UnitAccount::endOfDay((int)$value) : ($value === '' ? null : $value)],
            ['until_at', 'integer', 'message' => 'Некорректная дата.'],
            ['note', 'trim'],
            ['note', 'string', 'max' => 500],
            ['note', 'default', 'value' => ''],
            ['user_id', 'validateAccess', 'skipOnError' => true],
        ];
    }

    /** The person of an access never changes: another one is another access. */
    public function scenarios()
    {
        $scenarios = parent::scenarios();
        if (!$this->isNewRecord) {
            $scenarios[self::SCENARIO_DEFAULT] = ['until_at', 'note', '!user_id'];
        }
        return $scenarios;
    }

    public function validateAccess(): void
    {
        [$attribute, $refusal] = $this->refusal();
        $refusal === null || $this->addError($attribute, $refusal);
    }

    /** Why it cannot be saved: [attribute, text], text null — it can. */
    private function refusal(): array
    {
        $now = time();
        $works = $this->until_at === null || (int)$this->until_at >= $now;
        $attribute = $this->isNewRecord ? 'user_id' : 'until_at';
        if (!$this->isNewRecord && $this->current === null) {
            return ['note', 'Этот доступ уже убран. Добавьте человека заново.'];
        }
        if (!$works && ($this->isNewRecord || $this->isAttributeChanged('until_at', false))) {
            return ['until_at', 'Выберите сегодняшний день или более поздний.'];
        }
        if ($this->isNewRecord) {
            $person = CmsUser::findOne((int)$this->user_id);
            if (!$person || !$person->is_active) {
                return ['user_id', 'Человек не найден или его учётная запись отключена.'];
            }
            if ($company = Clients::standing((int)$this->user_id)['company']) {
                return ['user_id', 'Человек уже работает в SkeekS AI за счёт компании ' . $company . '. Отдельный доступ ему не нужен.'];
            }
            if ($invite = ClientInvites::effective((int)$this->user_id, $now)->one()) {
                return ['user_id', 'Этот человек уже впущен' . ($invite['until_at'] === null ? ' без срока' : ' до ' . UnitAccount::format('d.m.Y', (int)$invite['until_at'])) . '. Срок меняется в списке.'];
            }
        }
        // One more person counts against the limit; a change of an access that works already does not.
        $former = $this->getOldAttribute('until_at');
        $worked = !$this->isNewRecord && ($former === null || (int)$former >= $now);
        $max = ClientInvites::max();
        if ($works && !$worked && (int)ClientInvites::effective(null, $now)->andWhere(['<>', 'i.id', (int)$this->id])->count() >= $max) {
            return [$attribute, 'Пробный доступ уже у ' . $max . ' человек, больше настройки CRM не разрешают. Уберите кого-нибудь из списка или увеличьте предел.'];
        }
        return [$attribute, null];
    }

    public function save($runValidation = true, $attributeNames = null)
    {
        return ClientInvites::exclusive(fn() => parent::save($runValidation, $attributeNames));
    }

    /** Under the lock: what the form has checked is asked again, also when it was saved without validation. */
    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        [$attribute, $refusal] = $this->refusal();
        if ($refusal !== null) {
            $this->addError($attribute, $refusal);
            return false;
        }
        if ($insert) {
            // The former access is over: it becomes history, the new one takes its place.
            static::updateAll(['current' => null, 'removed_at' => time()], ['user_id' => (int)$this->user_id, 'current' => 1]);
            $this->current = 1;
        }
        return true;
    }

    /** Takes the access back; the row stays. */
    public function delete()
    {
        $app = \Yii::$app;
        $done = ClientInvites::exclusive(fn(): int => static::updateAll(
            ['current' => null, 'removed_at' => time(), 'removed_by' => $app->has('user') && !$app->user->isGuest ? (int)$app->user->id : null], ['id' => (int)$this->id, 'current' => 1]));
        $this->refresh();
        return $done;
    }

    public function getUser()
    {
        return $this->hasOne(CmsUser::class, ['id' => 'user_id']);
    }

    public function isOver(?int $now = null): bool
    {
        return $this->until_at !== null && (int)$this->until_at < ($now ?? time());
    }

    public function asText()
    {
        return $this->user ? (string)$this->user->shortDisplayName : 'Человек №' . $this->user_id;
    }
}
