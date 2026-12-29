<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use yii\db\Query;

/**
 * Who of the clients works now and who is next (owner, 29.12.2026: runs at once by the tariff).
 *
 * How many runs a service may have at once: its own number (cms_ai_account.parallel, the card of the service), else that of its tariff
 * (`parallel` of a row of cmsAi.units.tariffs), else cmsAi.client.limits.parallel, else 1. A service that is over or switched off — 1.
 * An order above it is refused when it is sent (UsageLimits). What is accepted is never cut off: after a change of the tariff the runs
 * going now end as they are, the ones still waiting go by the new number.
 *
 * Places at the executor (cmsAi.client.parallel, fewer than `runs.maxConcurrent` of the machine: the rest is the studio's) are given one by one,
 * under one lock (RunJobHandler):
 *
 *   - while there are several places, one service never has all of them;
 *   - long work — a build of a site — has half of the places at most, and never the last one of several: short questions pass by it;
 *   - a project with a site has one run at a time, whoever sent it: two would write the same pages;
 *   - first the service with fewer runs going, then the one that waits longer; every AGE seconds of waiting are worth one run.
 *
 * Every waiting run asks for itself, in its own job. To be in the line it must have asked lately (`updated_at`, FRESH): a run whose job is stuck — its
 * site does not answer, the executor refuses it — steps aside by itself and holds nobody.
 */
final class ClientQueue
{
    public const AGE = 300;
    private const FRESH = 75;
    /** How long a run of a client takes while there is nothing to count from. */
    private const USUAL = 120;
    private const RECENT = 40;

    /** Places for all clients together. */
    public static function places(): int
    {
        return max(1, (int)(Clients::params()['parallel'] ?? RunJobHandler::CLIENT_RUNS));
    }

    /** Runs a service may have at once; $account — its row of cms_ai_account, null — it has none yet. */
    public static function allowed(?array $account, ?int $now = null): int
    {
        $usual = (int)((array)(Clients::params()['limits'] ?? []) + ['parallel' => 1])['parallel'];
        if ($account === null) {
            return max(0, $usual);
        }
        $deal = (new Query())->from('{{%cms_deal}}')->where(['id' => $account['cms_deal_id']])->select(['is_active', 'end_at'])->one();
        if (!$deal || !(int)$deal['is_active'] || ($deal['end_at'] !== null && (int)$deal['end_at'] <= ($now ?? time()))) {
            return 1;
        }
        if ((int)($account['parallel'] ?? 0) > 0) {
            return (int)$account['parallel'];
        }
        return UnitCrm::tariffs()[(string)($account['tariff'] ?? '')]['parallel'] ?? max(0, $usual);
    }

    public static function allowedOf(?int $deal, ?int $now = null): int
    {
        return self::allowed($deal ? ((new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deal])->one() ?: null) : null, $now);
    }

    /** May this waiting run take a place now. */
    public static function mayGo(int $run, ?int $now = null): bool
    {
        return in_array($run, self::next($now, $run)['go'], true);
    }

    /**
     * What to tell the person who waits: [ahead — runs that will go before his, minutes — a guess, reason — `site`: his own project is busy, `own`: his service has
     * all it may have, `line`: the line]. Null — it is his turn.
     *
     * @return array{ahead:int,minutes:int,reason:string}|null
     */
    public static function wait(int $run, ?int $now = null): ?array
    {
        $line = self::next($now, $run);
        if (in_array($run, $line['go'], true) || !isset($line['waiting'][$run])) {
            return null;
        }
        $ahead = (int)array_search($run, $line['order'], true);
        $reason = $line['why'][$run] ?? 'line';
        $seconds = self::usual();
        // Every place gives a turn once in a usual run; the ones going now are halfway on the average.
        $turns = $reason === 'line' ? intdiv($ahead, self::places()) + 0.5 : 0.5;
        return ['ahead' => $ahead, 'minutes' => max(1, (int)ceil($turns * $seconds / 60)), 'reason' => $reason];
    }

    /**
     * The line as it is: go — the runs that may take the free places, order — the waiting ones by their turn, why — what holds a run besides the line.
     * $asking is in the line whenever it asked last.
     */
    private static function next(?int $now, int $asking): array
    {
        $now ??= time();
        $rows = (new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')
            ->leftJoin(['t' => ProjectTargets::TABLE], 't.ai_project_id = c.ai_project_id')
            ->where(['r.status' => ChatApi::ACTIVE])->andWhere(['not', ['r.space_deal_id' => null]])
            ->select(['r.id', 'r.space_deal_id', 'r.deliveries', 'r.state', 'r.created_at', 'r.updated_at', 'r.kind', 'r.free', 'site' => 't.id', 'project' => 'c.ai_project_id'])
            ->orderBy(['r.id' => SORT_ASC])->all();
        $going = $waiting = $busy = [];
        $long = $taken = 0;
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $row['long'] = self::long($row);
            if ((int)$row['deliveries'] > 0) {
                $taken++;
                $going[$row['space_deal_id']] = ($going[$row['space_deal_id']] ?? 0) + 1;
                $long += (int)$row['long'];
                $row['site'] !== null && $busy[$row['project']] = true;
            } elseif ($id === $asking || $now - (int)$row['updated_at'] <= self::FRESH) {
                // Long work that waits for another one of its sort (RunWork::waits) takes no turn from the others.
                if ($id === $asking || !$row['long'] || RunWork::get()->waits($row) === null) {
                    $waiting[$id] = $row;
                }
            }
        }
        $places = self::places();
        $most = max(1, $places - 1);
        $longMost = max(1, intdiv($places, 2));
        $allowed = $why = $order = $go = [];
        $left = $waiting;
        while ($left) {
            uasort($left, static fn(array $a, array $b): int => [($going[$a['space_deal_id']] ?? 0) - intdiv($now - (int)$a['created_at'], self::AGE), (int)$a['created_at'], (int)$a['id']]
                <=> [($going[$b['space_deal_id']] ?? 0) - intdiv($now - (int)$b['created_at'], self::AGE), (int)$b['created_at'], (int)$b['id']]);
            $picked = null;
            foreach ($left as $id => $row) {
                $deal = (int)$row['space_deal_id'];
                $allowed[$deal] ??= self::allowedOf($deal, $now) ?: PHP_INT_MAX;
                $held = $row['site'] !== null && isset($busy[$row['project']]) ? 'site'
                    : (($going[$deal] ?? 0) >= min($allowed[$deal], $most) ? 'own' : ($row['long'] && $long >= $longMost ? 'line' : null));
                if ($held === null) {
                    $picked = $id;
                    break;
                }
                $why[$id] ??= $held;
            }
            if ($picked === null) {
                // Nobody else can go before somebody ends.
                array_push($order, ...array_keys($left));
                break;
            }
            $row = $left[$picked];
            unset($left[$picked]);
            $order[] = $picked;
            if ($taken >= $places) {
                // No place for him yet: his turn is known, and that is all.
                continue;
            }
            $taken++;
            $go[] = $picked;
            unset($why[$picked]);
            $going[$row['space_deal_id']] = ($going[$row['space_deal_id']] ?? 0) + 1;
            $long += (int)$row['long'];
            $row['site'] !== null && $busy[$row['project']] = true;
        }
        return ['go' => $go, 'order' => $order, 'waiting' => $waiting, 'why' => $why];
    }

    /** A build of a site: by its button or an order that has turned into one. */
    private static function long(array $run): bool
    {
        $state = json_decode((string)$run['state'], true) ?: [];
        return ($state['brief'] ?? null) !== null || !empty($state['building']);
    }

    /** Seconds an ordinary run of a client takes: the middle one of the last RECENT. */
    private static function usual(): int
    {
        $took = [];
        foreach ((new Query())->from(ChatApi::RUN)->where(['status' => 'succeeded', 'kind' => null])->andWhere(['not', ['space_deal_id' => null]])->andWhere(['>', 'delivered_at', 0])
            ->select(['state', 'took' => '(finished_at - delivered_at)'])->orderBy(['id' => SORT_DESC])->limit(self::RECENT)->all() as $row) {
            self::long($row) || $took[] = max(1, (int)$row['took']);
        }
        sort($took);
        return count($took) < 5 ? self::USUAL : $took[intdiv(count($took), 2)];
    }
}
