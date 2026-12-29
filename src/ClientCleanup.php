<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use Yii;
use yii\db\Query;

/**
 * Chats, projects and files of a client's service some days after its term is over (owner, 29.12.2026: five days, then everything is deleted unless it is prolonged).
 *
 *     'cmsAi' => ['client' => ['cleanup' => ['days' => 5, 'delete' => false, 'since' => '2027-01-15', 'keep' => [1761]]]]
 *
 * OFF until `delete` is true AND `since` is a day: without them nobody is written to and nothing goes, only plan() shows what would. `since` — the day it was switched on:
 * terms that were over before count their days from it. `keep` — services never touched (the studio's own).
 *
 * What is over is the TERM (cms_deal.end_at), not the units. A prolonged service has another end, so nothing written down for the former one holds any more. In the days
 * between the client reads and downloads as before and gives no orders (Clients::stopped).
 *
 * A letter before the end, at the end and a day before the deletion, each once. No deletion without the last one having gone to somebody at least a day before; a late one
 * moves the day. Held for an employee (release()): the same client has another working service — his files may belong there, they do not go over by themselves.
 *
 * The deletion cannot be undone. Everything is asked again under the locks of the service and its account, then the records go in one transaction: chats with messages,
 * attachments and runs, projects with memory and members. The folders go to the executor's trash after it, tried again until they are there. What stays: the service, its
 * account and the journal of units, the journal of pictures, requests and orders, and every site — it is a service of its own, only the tie to it is taken off.
 */
final class ClientCleanup
{
    public const TABLE = '{{%cms_ai_cleanup}}';
    public const REASON = 'service_ended';
    private const DAY = 86400;
    private const DEAL = '{{%cms_deal}}';

    public static function days(): int
    {
        return max(1, (int)(self::params()['days'] ?? 5));
    }

    /** The first second from which terms that are over are counted, null — the cleanup is off. */
    public static function since(): ?int
    {
        $day = self::params()['since'] ?? null;
        return (self::params()['delete'] ?? false) === true && is_string($day) ? UnitAccount::parseDay($day) : null;
    }

    /** Until when the chats and files of a service whose term is over are kept; null — nothing is going to be deleted. */
    public static function until(int $deal, int $end): ?int
    {
        $since = self::since();
        if ($since === null || self::kept($deal)) {
            return null;
        }
        $row = self::ready() ? self::row($deal, $end) : null;
        if ($row && $row['state'] !== 'wait') {
            return null;
        }
        return $row && $row['due_at'] ? (int)$row['due_at'] : UnitAccount::endOfDay(max($end, $since) + self::days() * self::DAY);
    }

    /** One pass: letters that are due, services to be deleted, folders left from a former pass. $log(level, message, data). */
    public static function run(?int $now = null, ?callable $log = null): array
    {
        $now ??= time();
        $log ??= static function (): void {
        };
        $summary = ['told' => 0, 'deleted' => 0, 'held' => 0, 'folders' => 0];
        if (self::since() === null || !self::ready()) {
            return $summary;
        }
        // Letters go in the daytime; nothing is lost by the hours: every step waits for its letter.
        $day = in_array((int)UnitAccount::format('G', $now), range(9, 20), true);
        foreach (self::plan($now) as $item) {
            if (!$day && in_array($item['step'], ['before', 'ended', 'last'], true)) {
                continue;
            }
            try {
                if ($item['step'] === 'held') {
                    $summary['held']++;
                } elseif ($item['step'] === 'delete') {
                    if (self::erase($item['deal'], $item['end'], $now)) {
                        $summary['deleted']++;
                        $log('warning', 'Данные SkeekS AI закончившейся услуги удалены', ['deal' => $item['deal'], 'chats' => $item['chats'], 'projects' => $item['projects']]);
                    }
                } elseif (in_array($item['step'], ['before', 'ended', 'last'], true)) {
                    $told = self::tell($item, $now);
                    $summary['told'] += $told;
                    $log($told ? 'info' : 'warning', $told ? 'Клиент предупреждён об удалении данных SkeekS AI' : 'Предупредить некого: без письма данные не удаляются', ['deal' => $item['deal'], 'step' => $item['step'], 'people' => $told]);
                }
            } catch (\Throwable $e) {
                $log('warning', 'Чистка услуги SkeekS AI не выполнена: ' . $e->getMessage(), ['deal' => $item['deal'], 'step' => $item['step']]);
            }
        }
        foreach ((new Query())->from(self::TABLE)->where(['state' => 'files'])->all() as $row) {
            $summary['folders'] += self::folders($row, $log);
        }
        return $summary;
    }

    /**
     * What stands before every service whose term ends soon or is over, for run() and for an employee (cms-ai-units/cleanup); changes nothing. Counted as if it were on when it is off.
     *
     * @return list<array{deal:int,name:string,end:int,due:int,step:string,why:?string,chats:int,projects:int,bytes:int,people:int}> step: before, ended, last, delete — to be done
     *     now; wait; held — an employee decides; kept — never
     */
    public static function plan(?int $now = null): array
    {
        $now ??= time();
        $since = self::since() ?? $now;
        $rows = (new Query())->from(['d' => self::DEAL])->innerJoin(['a' => UnitAccount::ACCOUNT], 'a.cms_deal_id = d.id')->where(['>', 'd.end_at', 0])
            ->andWhere(['<=', 'd.end_at', $now + UnitCrm::warnDays() * self::DAY])->select(['d.id', 'd.name', 'd.end_at', 'd.cms_company_id', 'd.cms_user_id'])->orderBy('d.end_at')->all();
        $result = [];
        foreach ($rows as $deal) {
            $id = (int)$deal['id'];
            $end = (int)$deal['end_at'];
            $chats = (int)(new Query())->from(ChatApi::CHAT)->where(['space_deal_id' => $id])->count();
            $projects = (int)(new Query())->from(Projects::TABLE)->where(['space_deal_id' => $id])->count();
            if (!$chats && !$projects) {
                continue;
            }
            $row = self::ready() ? self::row($id, $end) : null;
            $due = $row && $row['due_at'] ? (int)$row['due_at'] : UnitAccount::endOfDay(max($end, $since) + self::days() * self::DAY);
            $told = static fn(string $what): bool => (int)($row[$what] ?? 0) > 0;
            $why = null;
            if (self::kept($id)) {
                [$step, $why] = ['kept', 'в списке услуг, которые не чистятся'];
            } elseif ($end > $now) {
                $step = $told('before_at') ? 'wait' : 'before';
            } elseif (($other = self::other($deal, $now)) !== null && !$told('released_at')) {
                [$step, $why] = ['held', 'у этого клиента действует услуга №' . $other . ': возможно, чаты и файлы нужны в ней'];
            } elseif (!$told('ended_at')) {
                $step = 'ended';
            } elseif (!$told('last_at')) {
                $step = $now >= $due - self::DAY * 3 / 2 ? 'last' : 'wait'; // noon of the day before
            } elseif ((int)$row['told'] < 1) {
                // Nobody had an address: tried again every day, an employee sees it in the list.
                [$step, $why] = [$now >= (int)$row['last_at'] + self::DAY ? 'last' : 'wait', 'предупредить некого: нет почты'];
            } else {
                $step = $now > $due && $now >= (int)$row['last_at'] + self::DAY ? 'delete' : 'wait';
            }
            $result[] = ['deal' => $id, 'name' => (string)$deal['name'], 'end' => $end, 'due' => $due, 'step' => $step, 'why' => $why, 'chats' => $chats, 'projects' => $projects,
                'bytes' => (int)(new Query())->from(['w' => Workspace::TABLE])->innerJoin(['p' => Projects::TABLE], 'p.id = w.ai_project_id')->where(['p.space_deal_id' => $id])->sum('w.used_bytes'),
                'people' => count(self::addresses($id))];
        }
        return $result;
    }

    /** An employee has looked: the files are not needed in the client's other service. The days go on as usual. */
    public static function release(int $deal, ?int $now = null): bool
    {
        $now ??= time();
        $end = (int)(new Query())->from(self::DEAL)->where(['id' => $deal])->select('end_at')->scalar();
        if ($end <= 0 || $end > $now) {
            return false;
        }
        self::mark($deal, $end, ['released_at' => $now], $now);
        return true;
    }

    // ---------- letters ----------

    /** The letters of a step; the mark is written before they go, so two passes never write twice. @return int people */
    private static function tell(array $item, int $now): int
    {
        $step = $item['step'];
        $due = $step === 'last' ? max($item['due'], UnitAccount::endOfDay($now + self::DAY)) : $item['due'];
        $to = self::addresses($item['deal']);
        self::mark($item['deal'], $item['end'], [$step . '_at' => $now] + ($step === 'before' ? [] : ['due_at' => $due]) + ($step === 'last' ? ['told' => 0] : []), $now);
        [$subject, $text] = self::letter($step, $item['end'], $due, $now);
        $sent = 0;
        foreach ($to as $address) {
            try {
                $sent += Yii::$app->mailer->compose()->setFrom([Yii::$app->cms->adminEmail => Yii::$app->cms->appName])->setTo($address)->setSubject($subject)->setTextBody($text)->send() ? 1 : 0;
            } catch (\Throwable $e) {
                Yii::warning('A letter about the end of a SkeekS AI service was not sent: ' . get_class($e), self::class);
            }
        }
        $step === 'last' && self::mark($item['deal'], $item['end'], ['told' => $sent], $now);
        return $sent;
    }

    /** @return array{0:string,1:string} subject and text */
    public static function letter(string $step, int $end, int $due, int $now): array
    {
        $ends = UnitGate::date($end, $now);
        $until = UnitGate::date($due, $now);
        $tail = "\n\nГотовые сайты это не затронет: они работают по своим услугам.\n\nЕсли нужна помощь, ответьте на это письмо.\nКоманда SkeekS";
        $save = 'Если услуга больше не нужна, скачайте важные файлы: чаты и проекты открываются как обычно.';
        return match ($step) {
            'before' => ['SkeekS AI: услуга действует до ' . $ends, "Здравствуйте!\n\nСрок услуги SkeekS AI заканчивается " . $ends . '. Продлите её, и всё останется на своих местах: чаты, проекты и файлы.' . "\n\n"
                . 'Если не продлить, мы сохраним их ещё ' . self::days() . ' ' . self::plural(self::days()) . ', до ' . $until . ' включительно, а потом удалим.' . $tail],
            'ended' => ['SkeekS AI: срок услуги закончился', "Здравствуйте!\n\nСрок услуги SkeekS AI закончился " . $ends . '. Чаты, проекты и файлы мы храним до ' . $until . ' включительно, потом удалим.' . "\n\n"
                . 'Чтобы ничего не потерять, продлите услугу до этого дня. ' . $save . $tail],
            'last' => ['SkeekS AI: ' . $until . ' последний день хранения файлов', "Здравствуйте!\n\nСрок услуги SkeekS AI закончился " . $ends . '. ' . mb_strtoupper(mb_substr($until, 0, 1)) . mb_substr($until, 1)
                . ' последний день, когда доступны ваши чаты, проекты и файлы. После этого мы их удалим, вернуть их будет нельзя.' . "\n\nПродлите услугу, и всё сохранится. " . $save . $tail],
        };
    }

    private static function plural(int $n): string
    {
        return $n % 10 === 1 && $n % 100 !== 11 ? 'день' : ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14) ? 'дня' : 'дней');
    }

    /** Addresses of the people who use the service. @return string[] */
    private static function addresses(int $deal): array
    {
        $found = [];
        foreach (\skeeks\cms\models\CmsUser::find()->where(['id' => Clients::people($deal) ?: [0]])->all() as $user) {
            $email = mb_strtolower(trim((string)$user->email));
            filter_var($email, FILTER_VALIDATE_EMAIL) && $found[$email] = $email;
        }
        return array_values($found);
    }

    // ---------- the deletion ----------

    /** Asked again under the locks: a service prolonged a minute ago keeps everything. False — it is not to be deleted. */
    private static function erase(int $deal, int $end, int $now): bool
    {
        $db = Yii::$app->db;
        return $db->transaction(static function () use ($db, $deal, $end, $now): bool {
            $service = $db->createCommand('SELECT id, name, end_at, cms_company_id, cms_user_id FROM ' . self::DEAL . ' WHERE id = :id FOR UPDATE', [':id' => $deal])->queryOne();
            $account = (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deal])->select('id')->scalar();
            $account && UnitAccount::lock((int)$account);
            $row = $db->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE cms_deal_id = :d AND term_end = :e FOR UPDATE', [':d' => $deal, ':e' => $end])->queryOne();
            if (!$service || (int)$service['end_at'] !== $end || $end > $now || self::since() === null || self::kept($deal) || !$row || $row['state'] !== 'wait' || (int)$row['told'] < 1
                || (int)$row['due_at'] >= $now || (int)$row['last_at'] > $now - self::DAY || (self::other($service, $now) !== null && !$row['released_at'])) {
                return false;
            }
            $chats = array_map('intval', (new Query())->from(ChatApi::CHAT)->where(['space_deal_id' => $deal])->select('id')->column());
            $projects = array_map('intval', (new Query())->from(Projects::TABLE)->where(['space_deal_id' => $deal])->select('id')->column());
            if ((new Query())->from(ChatApi::RUN)->where(['chat_id' => $chats, 'status' => ChatApi::ACTIVE])->exists()
                || (new Query())->from(ChatApi::CHAT)->where(['ai_project_id' => $projects])->andWhere(['or', ['space_deal_id' => null], ['<>', 'space_deal_id', $deal]])->exists()) {
                return false;
            }
            foreach ($chats as $chat) {
                ChatApi::remove($chat);
            }
            foreach ($projects as $project) {
                foreach ([Workspace::FILE, Workspace::TRASH, Workspace::TABLE, '{{%cms_ai_project_rules_edition}}', '{{%cms_ai_project_file_log}}'] as $table) {
                    $db->createCommand()->delete($table, ['ai_project_id' => $project])->execute();
                }
                RunWork::get()->forget($project);
                // Members, links and the tie to a site go with it (foreign keys); the site itself is a service of its own.
                $db->createCommand()->delete(Projects::TABLE, ['id' => $project])->execute();
            }
            $sites = $db->createCommand()->delete(Clients::SITE, ['cms_deal_id' => $deal])->execute();
            $db->createCommand()->update(UnitAccount::ACCOUNT, ['storage_used' => null, 'storage_at' => null], ['cms_deal_id' => $deal])->execute();
            self::mark($deal, $end, ['state' => 'files', 'summary' => json_encode(['at' => $now, 'chats' => count($chats), 'projects' => $projects, 'sites' => $sites, 'server' => Servers::ofDeal($deal)])], $now);
            Yii::$app->get('dealAccess')->writeDealLog(CmsDeal::findOne($deal), 'SkeekS AI: срок услуги закончился ' . UnitAccount::format('d.m.Y', $end) . ', чаты (' . count($chats) . ') и проекты (' . count($projects)
                . ') удалены. Расход юнитов и сайты сохранены.');
            return true;
        });
    }

    /** The folders of the projects to the executor's trash; what is not there yet is tried at the next pass. */
    private static function folders(array $row, callable $log): int
    {
        $summary = json_decode((string)$row['summary'], true) ?: [];
        $left = [];
        $moved = 0;
        $server = (string)($summary['server'] ?? Servers::MAIN);
        // A service that never got a server has no folders anywhere.
        foreach ($server === Servers::NOWHERE ? [] : (array)($summary['left'] ?? $summary['projects'] ?? []) as $project) {
            [$status, $data] = ExecutorClient::json('POST', '/workspaces/' . (int)$project . '/trash', ['reason' => self::REASON], [], 120, $server);
            if ($status === 200) {
                $moved++;
            } else {
                $left[] = (int)$project;
                $log('warning', 'Папка удалённого проекта пока не убрана у исполнителя', ['project' => (int)$project, 'status' => $status, 'error' => mb_substr((string)($data['error'] ?? ''), 0, 200)]);
            }
        }
        self::mark((int)$row['cms_deal_id'], (int)$row['term_end'], ['state' => $left ? 'files' : 'done', 'summary' => json_encode(['left' => $left] + $summary)], time());
        return $moved;
    }

    // ---------- rows ----------

    /** Another working SkeekS AI service of the same company or person. */
    private static function other(array $deal, int $now): ?int
    {
        $whose = $deal['cms_company_id'] ? ['d.cms_company_id' => $deal['cms_company_id']] : ['d.cms_company_id' => null, 'd.cms_user_id' => $deal['cms_user_id']];
        $id = (new Query())->from(['d' => self::DEAL])->innerJoin(['a' => UnitAccount::ACCOUNT], 'a.cms_deal_id = d.id')->where($whose + ['d.is_active' => 1])->andWhere(['<>', 'd.id', $deal['id']])
            ->andWhere(['or', ['d.end_at' => null], ['>', 'd.end_at', $now]])->select('d.id')->scalar();
        return $id ? (int)$id : null;
    }

    private static function kept(int $deal): bool
    {
        return in_array($deal, array_map('intval', (array)(self::params()['keep'] ?? [])), true);
    }

    private static function row(int $deal, int $end): ?array
    {
        return (new Query())->from(self::TABLE)->where(['cms_deal_id' => $deal, 'term_end' => $end])->one() ?: null;
    }

    private static function mark(int $deal, int $end, array $values, int $now): void
    {
        $values['updated_at'] = $now;
        Yii::$app->db->createCommand()->upsert(self::TABLE, ['cms_deal_id' => $deal, 'term_end' => $end, 'created_at' => $now] + $values, $values)->execute();
    }

    private static function ready(): bool
    {
        return Yii::$app->db->getTableSchema(self::TABLE) !== null;
    }

    private static function params(): array
    {
        return (array)(Clients::params()['cleanup'] ?? []);
    }
}
