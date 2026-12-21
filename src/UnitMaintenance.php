<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use Yii;
use yii\db\Query;

/**
 * The scheduled pass over unit accounts (platform-plan crm/ai-units.md, sections 4.5 and 6.2; step У2-4): the burn of
 * terms that are over and the two warnings of a term. Job `cms-ai.units` on the `maintenance` lane, scheduled by
 * cmsAgent, one at a time for the installation (UnitJobHandler); `cms-ai-units/maintain` runs the same pass by hand.
 *
 * - Burn: every account whose service ended with a positive balance — UnitAccount::burn, `burn:<Y-m-d of the end>`,
 *   once per term; an account with a run still working is skipped and burnt by a later pass (the run is debited from
 *   the ending term first).
 * - Warnings, each once per term (`warned_at`, `expiry_warned_at`; a grant clears both, a top-up the first): the
 *   balance below the share `warnShare` (0.2) of what was granted in the term, and `warnDays` days before the end of the term. The
 *   mark is set under the account lock, so two passes never warn twice; the notification goes after the mark is
 *   committed, to the employee of the last grant, else to the author of the service — kinds `cms-ai.units.low` and
 *   `cms-ai.units.expiring` of the core notifications. A client notification by the service waits for the general
 *   notifications of services (platform-plan crm/deal-as-service.md): `notifyClient` is the place it plugs into.
 */
final class UnitMaintenance
{
    public const JOB_TYPE = 'cms-ai.units';
    public const KIND_LOW = 'cms-ai.units.low';
    public const KIND_EXPIRING = 'cms-ai.units.expiring';

    /**
     * One pass. $log(level, message, data) gets what was done and what was skipped.
     *
     * @return array{burned:int, waiting:int, warned:int, notified:int, failed:int}
     */
    public static function run(?int $now = null, ?callable $log = null): array
    {
        $now ??= time();
        $log ??= static function (): void {
        };
        $summary = ['burned' => 0, 'waiting' => 0, 'warned' => 0, 'notified' => 0, 'failed' => 0];
        foreach (self::dueBurns($now) as $accountId) {
            try {
                $result = UnitAccount::burn($accountId, $now);
            } catch (\Throwable $e) {
                $summary['failed']++;
                $log('warning', 'Сгорание не записано: ' . $e->getMessage(), ['account' => $accountId]);
                continue;
            }
            if ($result['status'] === 'burned') {
                $summary['burned']++;
                $log('info', 'Остаток сгорел: ' . UnitCrm::units(-(int)$result['entry']['amount']) . ' юнитов', ['account' => $accountId]);
            } elseif ($result['status'] === 'active') {
                $summary['waiting']++;
                $log('info', 'Сгорание ждёт поручение, которое ещё выполняется', ['account' => $accountId]);
            }
        }
        foreach (self::dueWarnings($now) as $accountId) {
            try {
                $fired = self::warn($accountId, $now);
            } catch (\Throwable $e) {
                $summary['failed']++;
                $log('warning', 'Предупреждение не записано: ' . $e->getMessage(), ['account' => $accountId]);
                continue;
            }
            foreach ($fired as $kind => $text) {
                $summary['warned']++;
                try {
                    $summary['notified'] += self::notify($accountId, $kind, $text);
                } catch (\Throwable $e) {
                    $summary['failed']++;
                    $log('warning', 'Уведомление не отправлено: ' . $e->getMessage(), ['account' => $accountId, 'kind' => $kind]);
                }
                $log('info', $text, ['account' => $accountId]);
            }
        }
        return $summary;
    }

    /** Accounts whose service ended with a positive balance and whose term has not burnt yet. */
    public static function dueBurns(int $now): array
    {
        $rows = (new Query())->from(['a' => UnitAccount::ACCOUNT])->innerJoin(['d' => '{{%cms_deal}}'], 'd.id = a.cms_deal_id')
            ->where(['>', 'a.balance', 0])->andWhere(['not', ['d.end_at' => null]])->andWhere(['>', 'd.end_at', 0])
            ->andWhere(['<=', 'd.end_at', $now])->select(['a.id', 'd.end_at'])->all();
        $due = [];
        foreach ($rows as $row) {
            if (UnitAccount::entry((int)$row['id'], 'burn:' . date('Y-m-d', (int)$row['end_at'])) === null) {
                $due[] = (int)$row['id'];
            }
        }
        return $due;
    }

    /** Accounts of a running term with a warning due and not yet given (the check under the lock decides). */
    public static function dueWarnings(int $now): array
    {
        $share = UnitCrm::warnPermille();
        return array_map('intval', (new Query())->from(['a' => UnitAccount::ACCOUNT])->innerJoin(['d' => '{{%cms_deal}}'], 'd.id = a.cms_deal_id')
            ->where(['d.is_active' => 1])
            ->andWhere(['or', ['d.end_at' => null], ['>', 'd.end_at', $now]])
            ->andWhere(['or',
                ['and', ['a.warned_at' => null], ['>', 'a.granted', 0], 'a.balance * 1000 < a.granted * ' . $share],
                ['and', ['a.expiry_warned_at' => null], ['not', ['d.end_at' => null]], ['<=', 'd.end_at', $now + UnitCrm::warnDays() * 86400]],
            ])->select('a.id')->column());
    }

    /**
     * Gives the warnings of the account that are due and were not given in this term: kind => text. The marks are
     * written under the account lock; a repeat (another pass, the same term) returns nothing.
     */
    public static function warn(int $accountId, ?int $now = null): array
    {
        $now ??= time();
        return Yii::$app->db->transaction(static function () use ($accountId, $now) {
            $account = UnitAccount::lock($accountId);
            $deal = (new Query())->from('{{%cms_deal}}')->where(['id' => $account['cms_deal_id']])->select(['is_active', 'end_at'])->one();
            if (!$deal || !(int)$deal['is_active']) {
                return [];
            }
            $end = $deal['end_at'] ? (int)$deal['end_at'] : null;
            if ($end !== null && $end <= $now) {
                return [];
            }
            $fired = [];
            $marks = [];
            $balance = (int)$account['balance'];
            $granted = (int)$account['granted'];
            $term = $end === null ? '' : ' Срок услуги — до ' . UnitCrm::date($end, $now) . '.';
            if ($account['warned_at'] === null && UnitCrm::isLow($balance, $granted)) {
                $marks['warned_at'] = $now;
                $fired[self::KIND_LOW] = $balance < 0
                    ? 'Юниты SkeekS AI закончились, перерасход ' . UnitCrm::units(-$balance) . ' из ' . UnitCrm::units($granted) . '.' . $term
                    : 'Осталось ' . UnitCrm::units($balance) . ' юнитов SkeekS AI из ' . UnitCrm::units($granted) . '.' . $term;
            }
            if ($account['expiry_warned_at'] === null && UnitCrm::isExpiring($end, $now)) {
                $marks['expiry_warned_at'] = $now;
                $fired[self::KIND_EXPIRING] = 'Услуга SkeekS AI действует до ' . UnitCrm::date($end, $now)
                    . ($balance > 0 ? ', неизрасходованные юниты (' . UnitCrm::units($balance) . ') сгорят.' : '.');
            }
            if ($marks) {
                Yii::$app->db->createCommand()->update(UnitAccount::ACCOUNT, $marks, ['id' => $accountId])->execute();
            }
            return $fired;
        });
    }

    /** Notifies the employee of the service about a warning; the number of stored notifications. */
    public static function notify(int $accountId, string $kind, string $text): int
    {
        $account = UnitAccount::find($accountId);
        $deal = CmsDeal::findOne((int)$account['cms_deal_id']);
        if (!$deal) {
            return 0;
        }
        self::notifyClient($deal, $kind, $text);
        if (!Yii::$app->has('notifications') || ($userId = self::recipient($account, $deal)) === null) {
            return 0;
        }
        // The record is the link of the row (a job has no request to build a backend URL); one event per term.
        return count(Yii::$app->notifications->notify($userId, $kind, ['name' => $text, 'model' => $deal,
            'eventKey' => $kind . ':' . $accountId . ':' . (int)$account['term_started_at']]));
    }

    /**
     * Who is told: the employee who made the last grant, else the author of the service — active employees only.
     */
    public static function recipient(array $account, CmsDeal $deal): ?int
    {
        $granter = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $account['id'], 'kind' => ['grant', 'topup']])
            ->andWhere(['not', ['created_by' => null]])->orderBy(['id' => SORT_DESC])->select('created_by')->scalar();
        foreach (array_unique(array_filter([(int)$granter, (int)$deal->created_by])) as $userId) {
            $user = \skeeks\cms\models\CmsUser::findOne($userId);
            if ($user && $user->is_active && $user->is_worker) {
                return (int)$userId;
            }
        }
        return null;
    }

    /**
     * The client's notification by the service: the place for the general notifications of services (people of the
     * client with access to the service, their channels). Not wired yet — nothing is sent to clients.
     */
    public static function notifyClient(CmsDeal $deal, string $kind, string $text): void
    {
    }
}
