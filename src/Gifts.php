<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsDealType;
use skeeks\cms\models\CmsUser;
use skeeks\cms\rbac\CmsManager;
use Yii;
use yii\base\UserException;
use yii\db\Query;
use yii\web\ConflictHttpException;

/**
 * The personal service of a new person and its free units (platform-plan crm/ai-client.md, section 4): both appear with his first
 * message in the personal profile, not when he looks in.
 *
 * Once for a person and once for a phone, for good: every confirmed phone he has at that moment is kept as a fingerprint
 * (cms_ai_gift), whatever becomes of the account later. The fingerprint is there to recognise a number, not to hide it: numbers are
 * few enough to be tried one by one. Gifts are made one at a time (a named lock), so first messages sent at once make one service
 * and one gift; the unique phone, the key of the account and the key of the journal's entry stand behind the lock.
 *
 * Nothing of it is for somebody a service of a company is open to, also one that is over (Clients::standing): asked here again, under
 * the lock, because the service may have been made after his window was opened.
 *
 * An employee may make the same service himself (letIn()): it takes the place of the gift, for the person and for his phones.
 */
final class Gifts
{
    public const TABLE = '{{%cms_ai_gift}}';
    public const UNITS = 500000;
    public const DAYS = 30;
    /** Gifts of a day for all; params cmsAi.client.gift.perDay. */
    public const PER_DAY = 20;
    public const KIND_LIMIT = 'cms-ai.client.gifts';

    private const LOCK = 'cms-ai-gift';
    /** The words of the entry; those of 1.7.0 and 1.8.0 are told by them. */
    public const LET_IN_COMMENT = 'Впущен в SkeekS AI сотрудником';

    private const SPENT = 'Бесплатные юниты вам уже выдавались. Чтобы продолжить, выберите тариф.';

    /** @return array{units:int,days:int,perDay:int} */
    private static function config(): array
    {
        $gift = (array)(Clients::params()['gift'] ?? []);
        $number = static fn(string $key, int $default): int => is_numeric($gift[$key] ?? null) ? max(0, (int)$gift[$key]) : $default;
        return ['units' => $number('units', self::UNITS), 'days' => max(1, $number('days', self::DAYS)), 'perDay' => $number('perDay', self::PER_DAY)];
    }

    /** What is given: [units, days]. */
    public static function size(): array
    {
        return array_intersect_key(self::config(), ['units' => 1, 'days' => 1]);
    }

    /** Why the person without a personal service gets none now, null — his first message makes it. */
    public static function refusal(int $user): ?string
    {
        $standing = Clients::standing($user)['kind'];
        if ($standing === 'company') {
            return Clients::COMPANY_PAYS;
        }
        if ($standing === 'personal') {
            // Made by the studio and closed to him in its card, or without an account yet: not a reason for another one.
            return 'Ваша услуга SkeekS AI сейчас закрыта. Напишите нам, чтобы продолжить.';
        }
        $config = self::config();
        $type = UnitCrm::dealTypeId();
        $access = Yii::$app->get('dealAccess');
        if ($type === null || ($access->typeOpenLevels($type)[Clients::AREA] ?? 0) < Clients::LEVEL) {
            Yii::error('SkeekS AI: the service type is not open to clients (cms-ai-client/open-type).', self::class);
            return 'SkeekS AI сейчас недоступен. Попробуйте позже.';
        }
        if ($config['units'] <= 0) {
            return 'Чтобы начать, выберите тариф.';
        }
        $phones = self::phones($user);
        if (!$phones) {
            return 'Подтвердите телефон в профиле SkeekS: после этого вы получите бесплатные юниты и сможете начать.';
        }
        if ((new Query())->from(self::TABLE)->where(['or', ['user_id' => $user], ['phone_hash' => $phones]])->exists()) {
            return self::SPENT;
        }
        return self::today() >= $config['perDay'] ? 'Бесплатные юниты на сегодня закончились. Приходите завтра или выберите тариф.' : null;
    }

    /** The first message in the personal profile: the service with its units, once; the request goes on in it. */
    public static function start(): void
    {
        $user = (int)Yii::$app->user->id;
        $db = Yii::$app->db;
        if (!(int)$db->createCommand('SELECT GET_LOCK(:n, 15)', [':n' => self::LOCK])->queryScalar()) {
            throw new ConflictHttpException('Сейчас много новых пользователей. Отправьте сообщение ещё раз через минуту.');
        }
        try {
            $deal = Clients::personal($user);
            if ($deal === null) {
                if (($refusal = self::refusal($user)) !== null) {
                    throw new ConflictHttpException($refusal);
                }
                try {
                    $config = self::config();
                    $deal = $db->transaction(static fn(): int => self::make($user, $config['units'], time() + $config['days'] * 86400, 'gift:' . $user, 'Бесплатные юниты новому пользователю', 'person:' . $user, $user));
                } catch (UnitAccountOpenedException $e) {
                    // The key of the account outlives a deleted gift row or service: the person has had his.
                    throw new ConflictHttpException(self::SPENT);
                }
            }
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => self::LOCK])->queryScalar();
        }
        self::tellLimit();
        Space::enter($deal);
        AiAccess::ensure();
    }

    /**
     * «Впустить в SkeekS AI»: the personal service of a person made by an employee, with units until the end of a day (ClientLetInForm). Under the
     * lock of the gifts, so two clicks, two employees or the person's own first message make one service; the same form again finds what it
     * has made ($source is its key, kept in the journal as `letin:…`: UnitAccount::origin tells such units from a tariff). His confirmed phones are remembered as with a gift. A phone he confirms later is not: he himself gets
     * no gift anyway, having a service. The limit of gifts of a day does not hold an employee, but what he gives counts in it.
     *
     * @return array{deal:int,repeated:bool}
     */
    public static function letIn(int $user, int $units, int $termEnd, string $source, ?int $lead = null): array
    {
        $source = (string)preg_replace('/^form:/', UnitAccount::LET_IN . ':', $source);
        $db = Yii::$app->db;
        if (!(int)$db->createCommand('SELECT GET_LOCK(:n, 15)', [':n' => self::LOCK])->queryScalar()) {
            throw new UserException('Сейчас создаётся другая услуга. Повторите через минуту.');
        }
        try {
            $made = (new Query())->from(['e' => UnitAccount::ENTRY])->innerJoin(['a' => UnitAccount::ACCOUNT], 'a.id = e.account_id')->innerJoin(['d' => '{{%cms_deal}}'], 'd.id = a.cms_deal_id')
                ->where(['e.source' => $source, 'd.cms_user_id' => $user, 'd.cms_company_id' => null])->select('d.id')->scalar();
            if ($made) {
                return ['deal' => (int)$made, 'repeated' => true];
            }
            if (($refusal = self::letInRefusal($user)) !== null) {
                throw new UserException($refusal);
            }
            // The key of a former service that is gone stays taken: an employee may still let the person in.
            $key = UnitAccount::byOpenKey('person:' . $user) === null ? 'person:' . $user : $source;
            return ['deal' => $db->transaction(static fn(): int => self::make($user, $units, $termEnd, $source, self::LET_IN_COMMENT, $key, (int)Yii::$app->user->id, $lead)), 'repeated' => false];
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => self::LOCK])->queryScalar();
        }
    }

    /** Why an employee is not to make a personal service for this person, null — he may. */
    public static function letInRefusal(int $user): ?string
    {
        $type = UnitCrm::dealTypeId();
        if ($type === null || (Yii::$app->get('dealAccess')->typeOpenLevels($type)[Clients::AREA] ?? 0) < Clients::LEVEL) {
            return 'Тип услуги «SkeekS AI» не открыт клиентам: включите область «SkeekS AI» в форме типа услуги.';
        }
        if (!(new Query())->from('{{%cms_user}}')->where(['id' => $user, 'is_active' => 1])->exists()) {
            return 'Человек не найден или его учётная запись отключена.';
        }
        $standing = Clients::standing($user);
        return match ($standing['kind']) {
            'company' => 'Человек уже работает в SkeekS AI за счёт услуги №' . $standing['deal'] . ' (' . $standing['name'] . ').',
            'personal' => 'У человека уже есть личная услуга SkeekS AI №' . $standing['deal'] . '. Юниты и срок меняются в ней.',
            'contact' => 'У компании человека (' . $standing['name'] . ') есть услуга SkeekS AI №' . $standing['deal'] . '. Дайте ему доступ в карточке этой услуги, блок «Доступ и уведомления».',
            default => null,
        };
    }

    /** Is there a confirmed phone: without one the person is not told from another account of his. */
    public static function phoneConfirmed(int $user): bool
    {
        return self::phones($user) !== [];
    }

    private static function make(int $user, int $units, int $termEnd, string $source, string $comment, string $openKey, int $by, ?int $lead = null): int
    {
        $type = CmsDealType::findOne(UnitCrm::dealTypeId());
        $deal = new CmsDeal();
        $deal->loadDefaultValues();
        $deal->setAttributes(['cms_deal_type_id' => $type->id, 'cms_company_id' => null, 'cms_user_id' => $user, 'name' => UnitCrm::DEAL_TYPE, 'is_active' => 1,
            'is_periodic' => (int)$type->is_periodic, 'period' => $type->period, 'amount' => 0, 'start_at' => time(), 'description' => ''], false);
        if ($lead !== null && $deal->hasAttribute('cms_lead_id')) {
            // The service stands in the deal it came from; a deal of another client keeps out of it.
            $deal->cms_lead_id = $lead;
            $deal->validate(['cms_lead_id']) || $deal->cms_lead_id = null;
            $deal->clearErrors();
        }
        if (!$deal->save()) {
            throw new \RuntimeException('Личная услуга не создана: ' . implode(' ', $deal->getFirstErrors()));
        }
        $account = UnitAccount::open((int)$deal->id, $by, $openKey);
        // After a refusal() none of them is known; an employee may let in a person whose phone has had its gift.
        $phones = self::phones($user);
        foreach (array_diff($phones, (new Query())->from(self::TABLE)->where(['phone_hash' => $phones])->select('phone_hash')->column()) as $phone) {
            Yii::$app->db->createCommand()->insert(self::TABLE, ['phone_hash' => $phone, 'user_id' => $user, 'cms_deal_id' => (int)$deal->id,
                'units' => $units, 'created_at' => time()])->execute();
        }
        UnitAccount::grant($account, $units, $source, ['termEnd' => $termEnd, 'userId' => $by, 'comment' => $comment]);
        return (int)$deal->id;
    }

    /** Fingerprints of the person's confirmed phones. @return string[] */
    private static function phones(int $user): array
    {
        $result = [];
        foreach ((new Query())->from('{{%cms_user_phone}}')->where(['cms_user_id' => $user, 'is_approved' => 1])->select('value')->column() as $phone) {
            $digits = (string)preg_replace('/\D+/', '', (string)$phone);
            if (strlen($digits) >= 10) {
                $result[] = hash('sha256', 'skeeks-ai-gift:' . (strlen($digits) === 11 && $digits[0] === '8' ? '7' . substr($digits, 1) : $digits));
            }
        }
        return array_values(array_unique($result));
    }

    private static function today(): int
    {
        $since = (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', time()));
        return (int)(new Query())->from(self::TABLE)->where(['>=', 'created_at', $since])->count('DISTINCT cms_deal_id');
    }

    /** The last gift of the day is given: the studio is told, once a day. A failure never stops the client. */
    private static function tellLimit(): void
    {
        try {
            $config = self::config();
            if (self::today() < $config['perDay'] || !Yii::$app->has('notifications')) {
                return;
            }
            $ids = array_filter(array_map('intval', (array)(Clients::params()['notify'] ?? [])));
            $ids = $ids ?: CmsUser::find()->andWhere(['id' => Yii::$app->authManager->getUserIdsByRole(CmsManager::ROLE_ADMIN), 'is_active' => 1])->select('id')->column();
            Yii::$app->notifications->notify($ids, self::KIND_LIMIT, ['name' => 'SkeekS AI: бесплатные юниты на сегодня закончились, выдано подарков — ' . $config['perDay'] . '.',
                'eventKey' => self::KIND_LIMIT . ':' . UnitAccount::format('Y-m-d', time())]);
        } catch (\Throwable $e) {
            Yii::error($e, self::class);
        }
    }
}
