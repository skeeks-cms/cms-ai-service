<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\communication\helpers\MailUi;
use skeeks\cms\communication\models\CmsCommMessage;
use skeeks\cms\communication\send\SendWindowInterface;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\User;
use skeeks\cms\widgets\admin\CrmContactBlockWidget;
use Yii;
use yii\db\Query;
use yii\helpers\Html;

/**
 * «Передать клиенту»: an employee sends the person of a deal the link to his ready site (docs/site-order.md). Only a person sends, by the common window «Отправить клиенту» of
 * skeeks/cms-communication (SiteHandover is what it sends): chats, mail, rights, the feed of the deal are all its own. Here is only whether the site is ready and who gave it when.
 *
 * Ready is three things: the build is over (the brief of the project), the site is there and is on (TargetKind::open(), by the CRM's own data), and, when the window is opened, it answers.
 */
final class SiteHandovers
{
    /** The type of the sendable; it is in addresses of windows. */
    public const TYPE = 'ready_site';
    /** Two windows of two employees: the second is told so soon after the first instead of sending the same. */
    private const FRESH = 300;

    /** The common window is there and knows how to show a thing with channels of its own. */
    public static function available(): bool
    {
        return interface_exists(SendWindowInterface::class) && Yii::$app->has('communication') && SiteOrders::installed();
    }

    /** Has the deal a site and may it be given: `url`, `reason` — why not, `handed` — [at, by, state, failed]. $ask — also ask the site itself, a few seconds. */
    public static function state(CmsLead $lead, bool $ask = false): array
    {
        $row = SiteOrders::row((int)$lead->id);
        $state = ['url' => '', 'reason' => null, 'handed' => $row ? self::handed($row) : null];
        if (!$row || $row['target'] === null || !$row['ai_project_id']) {
            return ['reason' => $row ? 'Сайт ещё создаётся: нажмите «Продолжить создание» в блоке «Бриф сайта».' : 'Сайта ещё нет: его собирают из блока «Бриф сайта».'] + $state;
        }
        if (SiteBrief::get((int)$row['ai_project_id'])['state'] !== 'made') {
            return ['reason' => 'Сайт ещё не собран: сборка в чате проекта не закончена.'] + $state;
        }
        [$code, $id] = explode(':', (string)$row['target']);
        $kind = ProjectTargets::kinds()[$code] ?? null;
        $site = $kind ? $kind->open((int)$id, $ask) : ['url' => '', 'reason' => 'Сайты этого вида сейчас не подключены.'];
        return ['url' => (string)$site['url'], 'reason' => $site['reason'] ?? ((string)$site['url'] === '' ? 'У сайта нет адреса.' : null)] + $state;
    }

    private static function handed(array $row): ?array
    {
        if (empty($row['handed_at'])) {
            return null;
        }
        $message = $row['handed_message_id'] && class_exists(CmsCommMessage::class) ? CmsCommMessage::findOne((int)$row['handed_message_id']) : null;
        return ['at' => (int)$row['handed_at'], 'by' => UnitCrm::userNames([(int)$row['handed_by']])[(int)$row['handed_by']] ?? 'сотрудник', 'state' => $message ? mb_strtolower($message->statusName) : '',
            'failed' => $message !== null && $message->status === CmsCommMessage::STATUS_FAILED];
    }

    /** «28.12.2026 в 14:05, Анна Петрова: отправлено». */
    public static function told(array $handed): string
    {
        return UnitAccount::format('d.m.Y', $handed['at']) . ' в ' . UnitAccount::format('H:i', $handed['at']) . ', ' . $handed['by'] . ($handed['state'] === '' ? '' : ': ' . $handed['state']);
    }

    /** Before the link is given, inside the transaction of the message: the row is held, so of two employees at once one is told of the other. Null — go on. */
    public static function hold(int $lead): ?string
    {
        Yii::$app->db->createCommand('SELECT id FROM ' . SiteOrders::TABLE . ' WHERE cms_lead_id = :id FOR UPDATE', [':id' => $lead])->queryScalar();
        $row = (new Query())->from(SiteOrders::TABLE)->where(['cms_lead_id' => $lead])->one();
        $handed = $row ? self::handed($row) : null;
        return $handed && !$handed['failed'] && $handed['at'] > time() - self::FRESH ? 'Сайт только что передали: ' . self::told($handed) . '. Ещё раз — через пять минут.' : null;
    }

    public static function mark(int $lead, int $user, int $message): void
    {
        Yii::$app->db->createCommand()->update(SiteOrders::TABLE, ['handed_at' => time(), 'handed_by' => $user, 'handed_message_id' => $message], ['cms_lead_id' => $lead])->execute();
    }

    /** The deal the employee sees and that may have a site by a brief. */
    public static function lead(int $id, ?User $user = null): ?CmsLead
    {
        $lead = $id > 0 && !Space::isClient() ? CmsLead::find()->forManager($user)->andWhere([CmsLead::tableName() . '.id' => $id])->one() : null;
        return $lead && SiteRequests::is($lead) ? $lead : null;
    }

    // ---------- the cards ----------

    /** Rows of the block «Где ждёт ответа» of the deal: the site and the button, or why there is none. */
    public static function cardRows(CmsLead $lead): string
    {
        if (!self::available()) {
            return '';
        }
        $state = self::state($lead);
        $handed = $state['handed'];
        return UnitCrmActions::row('globe', 'Готовый сайт', $handed ? ($handed['failed'] ? 'Не дошёл до клиента' : 'Передан клиенту') : ($state['reason'] === null ? 'Можно передать' : 'Пока не передать'),
                implode(' ', array_filter([$handed ? self::told($handed) . '.' : '', (string)$state['reason']])))
            . ($state['reason'] !== null ? '' : Html::a(CrmContactBlockWidget::icon('send', 16) . ' ' . Html::encode($handed ? 'Передать ещё раз' : 'Передать клиенту'), '#',
                ['class' => 'sx-contact-add', 'data-pjax' => '0', 'aria-haspopup' => 'dialog', 'onclick' => MailUi::sendOnClick(self::TYPE . ':' . (int)$lead->id, $lead)]));
    }

    /** For the card of the brief in a chat: null — the project is not of a deal the employee sees. */
    public static function ofProject(int $project): ?array
    {
        $id = $project > 0 && self::available() ? (new Query())->select('cms_lead_id')->from(SiteOrders::TABLE)->where(['ai_project_id' => $project])->scalar() : null;
        $lead = $id ? self::lead((int)$id) : null;
        if (!$lead) {
            return null;
        }
        $state = self::state($lead);
        return ['reason' => $state['reason'], 'told' => $state['handed'] ? self::told($state['handed']) : null, 'failed' => $state['handed']['failed'] ?? false]
            + ($state['reason'] === null ? ['url' => MailUi::sendUrl(self::TYPE . ':' . (int)$lead->id, $lead)] : []);
    }
}
