<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\ai\service\models\AiClientInvite;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsUser;
use Yii;
use yii\base\UserException;
use yii\db\Query;

/**
 * Trial access: people an employee lets into SkeekS AI while the door is closed to the rest (platform-plan crm/ai-client.md, section 12;
 * step К1-5). It opens the door only (Clients::admits): the personal service and its free units appear with the first message, as for
 * everybody (Gifts).
 *
 * The record is AiClientInvite; its rules hold for every way of saving it. Changes go one by one (exclusive()): the limit of people and
 * «one access of a person» are counted under a named lock. Over or taken back — the door is closed from the next request on, chats and
 * files stay; a run the executor already has goes on to its end (Clients::uses).
 */
final class ClientInvites
{
    public const TABLE = '{{%cms_ai_client_invite}}';
    public const PERMISSION = 'cmsAi/clientInvite';
    public const ROUTE = '/cmsAiService/admin-ai-client-invite';
    /** People with an access at once; params cmsAi.client.trial.max. */
    public const MAX = 20;

    private const LOCK = 'cms-ai-client-invite';

    /** The project has clients on: the section exists. */
    public static function exists(): bool
    {
        return (Clients::params()['enabled'] ?? false) === true;
    }

    public static function allowed(): bool
    {
        return self::exists() && !Space::isClient() && Yii::$app->has('user') && !Yii::$app->user->isGuest && Yii::$app->user->can(self::PERMISSION);
    }

    public static function max(): int
    {
        $max = ((array)(Clients::params()['trial'] ?? []))['max'] ?? null;
        return is_numeric($max) ? max(0, (int)$max) : self::MAX;
    }

    /** Accesses that work at this moment, of one person or of all. */
    public static function effective(?int $user = null, ?int $now = null): Query
    {
        return (new Query())->from(['i' => self::TABLE])->where(['i.current' => 1])->andWhere(['or', ['i.until_at' => null], ['>=', 'i.until_at', $now ?? time()]])->andFilterWhere(['i.user_id' => $user]);
    }

    /** One change at a time, for all of the installation. */
    public static function exclusive(callable $change)
    {
        $db = Yii::$app->db;
        if (!(int)$db->createCommand('SELECT GET_LOCK(:n, 10)', [':n' => self::LOCK])->queryScalar()) {
            throw new UserException('Список сейчас меняет другой сотрудник. Повторите через минуту.');
        }
        try {
            return $change();
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => self::LOCK])->queryScalar();
        }
    }

    /**
     * The person of a request that has become a deal, null — the deal is not from SkeekS AI. From the record of the source, which
     * ClientRequests wrote for a signed-in person, never from the words of the request or the client chosen in the deal later.
     */
    public static function personOf(CmsLead $lead): ?CmsUser
    {
        $user = ClientRequests::personOf((string)$lead->source_type, (string)$lead->source_ref);
        return $user === null ? null : CmsUser::findOne($user);
    }

    /**
     * How people stand with SkeekS AI, for a page of the list at once: user id => `phone` — is there a confirmed one, `company` — the
     * name of a company whose service is open to him, `balance` — of the personal service, null — none yet, `used` — when he wrote last.
     */
    public static function facts(array $users): array
    {
        $users = array_values(array_unique(array_map('intval', $users)));
        $facts = array_fill_keys($users, ['phone' => false, 'company' => null, 'balance' => null, 'used' => null]);
        if (!$users) {
            return [];
        }
        foreach ((new Query())->from('{{%cms_user_phone}}')->where(['cms_user_id' => $users, 'is_approved' => 1])->select('cms_user_id')->distinct()->column() as $user) {
            $facts[(int)$user]['phone'] = true;
        }
        foreach ((new Query())->from(ChatApi::RUN)->where(['created_by' => $users])->andWhere(['not', ['space_deal_id' => null]])->select(['created_by', 'at' => 'MAX(created_at)'])->groupBy('created_by')->all() as $row) {
            $facts[(int)$row['created_by']]['used'] = (int)$row['at'];
        }
        foreach ($users as $user) {
            $facts[$user] = Clients::standing($user) + $facts[$user];
        }
        return $facts;
    }

    /** One line about the person's access now: [text, tone of a status]. */
    public static function state(int $user): array
    {
        $company = Clients::standing($user)['company'] ?? null;
        if ($company !== null) {
            return ['Работает за счёт компании ' . $company, 'success'];
        }
        $invite = self::effective($user)->one();
        if ($invite) {
            return ['Впущен' . ($invite['until_at'] === null ? ' без срока' : ' до ' . UnitAccount::format('d.m.Y', (int)$invite['until_at'])), 'success'];
        }
        if (Clients::listed($user)) {
            return ['Впущен настройками CRM', 'success'];
        }
        $last = AiClientInvite::find()->andWhere(['user_id' => $user])->orderBy(['id' => SORT_DESC])->limit(1)->one();
        return [$last === null ? 'Не впущен' : ($last->removed_at ? 'Доступ убран' : 'Срок доступа закончился'), ''];
    }
}
