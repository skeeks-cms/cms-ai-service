<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsLeadEmail;
use skeeks\cms\models\CmsLeadPhone;
use skeeks\cms\services\CmsLeadService;
use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\NotFoundHttpException;
use yii\web\TooManyRequestsHttpException;

/**
 * «Оставить заявку» of the chat (platform-plan crm/ai-client.md, step К1-2): a signed-in person asks for access or for a tariff, the CRM
 * gets a deal through its own service of inbound requests (CmsLeadService::createFromSource). It works while the door is closed — this
 * is what the closed screen offers — and it only makes: nothing is read back, the answer never tells the number of the deal, nor
 * whether it is a repeat.
 *
 * What the person has typed is data. It is kept as plain text of a limited length; a phone he has typed is a line of the text, never a
 * contact of the deal: by a contact the CRM finds the client, and a number of somebody else would tie the deal to that client.
 * Contacts are only the confirmed ones of his account.
 *
 *     'cmsAi' => ['client' => ['requests' => [
 *         'perPerson' => 3,      // of a person in a day
 *         'perDay' => 50,        // of all in a day
 *         'executor' => null,    // the responsible employee; none, or one who does not work with deals — the queue «Входящие заявки»
 *     ]]]
 */
final class ClientRequests
{
    public const KINDS = ['access' => 'доступ к чату', 'tariff' => 'выбор тарифа'];
    public const PER_PERSON = 3;
    public const PER_DAY = 50;
    public const TEXT = 1000;

    private const REF = 'skeeks-ai:';
    private const LOCK = 'cms-ai-client-request';

    /**
     * $data: `kind`, `key` — the site's key of this request, a repeat makes nothing; `comment`, `phone` — optional; `consent` —
     * [accepted: true, document: https address, version]. $profile — the profile a tariff is asked for, checked as every profile.
     */
    public static function create(array $data, ?string $profile = null): void
    {
        $user = Yii::$app->user->identity;
        $id = (int)$user->id;
        $kind = $data['kind'] ?? null;
        $key = $data['key'] ?? null;
        if (!is_string($kind) || !isset(self::KINDS[$kind]) || !is_string($key) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $key)) {
            throw new BadRequestHttpException('Некорректная заявка.');
        }
        $consent = self::consent($data['consent'] ?? null);
        $comment = self::text($data['comment'] ?? '', self::TEXT, true);
        $phone = self::text($data['phone'] ?? '', 40);
        if ($phone !== '' && !preg_match('/^\+?[0-9 ()\-]{6,40}$/D', $phone)) {
            throw new BadRequestHttpException('Проверьте номер телефона.');
        }
        $service = $profile === null || $profile === '' || $profile === Clients::PERSONAL_KEY ? null : self::service($profile, $id);
        $ref = self::REF . $id . ':' . $key;

        $db = Yii::$app->db;
        if (!(int)$db->createCommand('SELECT GET_LOCK(:n, 10)', [':n' => self::LOCK])->queryScalar()) {
            throw new ConflictHttpException('Не получилось отправить заявку. Повторите через минуту.');
        }
        try {
            if (self::sent($ref)->exists()) {
                return;
            }
            $config = (array)(Clients::params()['requests'] ?? []);
            $limit = static fn(string $name, int $default): int => is_numeric($config[$name] ?? null) ? max(0, (int)$config[$name]) : $default;
            $today = (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', time()));
            if ((int)self::sent(self::REF . $id . ':', true)->andWhere(['>=', 'created_at', $today])->count() >= $limit('perPerson', self::PER_PERSON)) {
                throw new TooManyRequestsHttpException('Заявка уже у нас, мы ответим. Новую можно отправить завтра.');
            }
            if ((int)self::sent(self::REF, true)->andWhere(['>=', 'created_at', $today])->count() >= $limit('perDay', self::PER_DAY)) {
                Yii::warning('SkeekS AI: the daily limit of requests is reached.', self::class);
                throw new TooManyRequestsHttpException('Сегодня заявок слишком много. Отправьте, пожалуйста, завтра.');
            }
            $name = self::text(trim((string)$user->displayName), 100);
            $lines = array_filter(['Заявка с сайта SkeekS AI: ' . self::KINDS[$kind] . '.', $service ? 'Услуга №' . $service['id'] . '.' : null, $phone !== '' ? 'Телефон, указанный в заявке: ' . $phone : null,
                $comment !== '' ? "Комментарий:\n" . $comment : null,
                'Согласие на обработку данных: ' . UnitAccount::format('d.m.Y H:i', $consent['at']) . ', версия «' . $consent['version'] . '», документ ' . $consent['document']]);
            (new CmsLeadService())->createFromSource([
                'source_type' => CmsLead::SOURCE_API, 'source_name' => 'SkeekS AI', 'source_ref' => $ref,
                'name' => 'SkeekS AI, ' . self::KINDS[$kind] . ($name !== '' ? ': ' . $name : ''), 'description' => implode("\n", $lines),
                'source_data' => ['kind' => $kind, 'user_id' => $id, 'service_id' => $service['id'] ?? null, 'phone' => $phone !== '' ? $phone : null, 'comment' => $comment, 'consent' => $consent],
                'cms_user_id' => $id, 'cms_company_id' => $service['company'] ?? null, 'executor_id' => self::executor($config['executor'] ?? null),
                'phones' => self::contacts('{{%cms_user_phone}}', $id, CmsLeadPhone::class), 'emails' => self::contacts('{{%cms_user_email}}', $id, CmsLeadEmail::class),
            ]);
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => self::LOCK])->queryScalar();
        }
    }

    /** The signed-in person a deal's source was written for, null — another source. */
    public static function personOf(string $type, string $ref): ?int
    {
        return $type === CmsLead::SOURCE_API && preg_match('/^' . preg_quote(self::REF, '/') . '([1-9][0-9]{0,9}):[A-Za-z0-9_-]{16,64}$/D', $ref, $m) ? (int)$m[1] : null;
    }

    /** The consent as it is kept in the deal; the time is ours. Without it there is no request. Extensions use it too, with text(), contacts() and executor(). */
    public static function consent($consent): array
    {
        $document = is_array($consent) ? self::text($consent['document'] ?? '', 300) : '';
        $version = is_array($consent) ? self::text($consent['version'] ?? '', 50) : '';
        if (($consent['accepted'] ?? null) !== true || $version === '' || !preg_match('~^https://[^\s<>"\'\\\\]+$~D', $document)) {
            throw new BadRequestHttpException('Чтобы отправить заявку, нужно согласие на обработку персональных данных.');
        }
        // How it was given and under what words, as the site tells: `send` — by sending a message under them, `check` — by a checkbox.
        $way = in_array($consent['way'] ?? null, ['send', 'check'], true) ? ['way' => $consent['way']] : [];
        $words = is_string($consent['words'] ?? null) ? mb_substr(trim((string)preg_replace('/\s+/u', ' ', mb_scrub($consent['words'], 'UTF-8'))), 0, 300) : '';
        return ['document' => $document, 'version' => $version, 'at' => time()] + $way + ($words !== '' ? ['words' => $words] : []);
    }

    /** One line (or, with $lines, several) of plain text; longer or not a text — refused, never cut in silence. */
    public static function text($value, int $length, bool $lines = false): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $length) {
            throw new BadRequestHttpException('Слишком длинный или некорректный текст заявки: комментарий — до ' . self::TEXT . ' знаков.');
        }
        // Control and invisible direction characters could hide what an employee reads.
        $value = (string)preg_replace($lines ? '/[^\P{C}\n]+/u' : '/\p{C}+/u', ' ', str_replace(["\r\n", "\r"], "\n", $value));
        return trim((string)preg_replace('/\n{3,}/', "\n\n", $value));
    }

    /** The service of the profile, when it is the person's: [id, company]. */
    private static function service(string $profile, int $user): array
    {
        if (!preg_match('/^[1-9][0-9]{0,8}$/D', $profile) || !Clients::uses((int)$profile, $user)) {
            throw new NotFoundHttpException('Профиль не найден.');
        }
        $company = (new Query())->from('{{%cms_deal}}')->where(['id' => (int)$profile])->select('cms_company_id')->scalar();
        return ['id' => (int)$profile, 'company' => $company ? (int)$company : null];
    }

    private static function sent(string $ref, bool $prefix = false): Query
    {
        return (new Query())->from(CmsLead::tableName())->where(['source_type' => CmsLead::SOURCE_API])->andWhere($prefix ? ['like', 'source_ref', $ref . '%', false] : ['source_ref' => $ref]);
    }

    public static function executor($id): ?int
    {
        if (!is_numeric($id) || (int)$id <= 0) {
            return null;
        }
        $works = (new Query())->from('{{%cms_user}}')->where(['id' => (int)$id, 'is_active' => 1, 'is_worker' => 1])->exists() && Yii::$app->authManager->checkAccess((int)$id, 'cms/admin-lead');
        $works || Yii::warning('SkeekS AI: the employee of params cmsAi.client.requests.executor does not work with deals, the request goes to the queue.', self::class);
        return $works ? (int)$id : null;
    }

    /** Confirmed contacts the deal would accept: an old one it finds wrong must not cost the whole request. @return string[] */
    public static function contacts(string $table, int $user, string $model): array
    {
        return array_values(array_filter(array_map('strval', (new Query())->from($table)->where(['cms_user_id' => $user, 'is_approved' => 1])->select('value')->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])->limit(5)->column()),
            static fn(string $value): bool => (new $model(['value' => $value]))->validate(['value'])));
    }
}
