<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;

/**
 * How many pictures runs of clients may make. Everybody's pictures are made by one generator of the executor with the studio's own connection
 * (skeeks-ai-runner, «Картинки»), whatever model leads the chat; its limit is common with employees. A client pays for a picture in units
 * (RunUnits, perImage), which protects neither that limit nor him from a debt: an order is taken with any balance above zero.
 *
 * A day of a service is bounded by its tariff (ClientTariff, `pictures`), all its people together. Above it stand:
 *
 *     'cmsAi' => ['client' => ['pictures' => [
 *         'perDay' => 1000,      // all clients together, a day of the CRM
 *         'perService' => 5,     // a service without a tariff; not given — no bound without one
 *         'perPerson' => 40,     // one person, whatever services he works in
 *         'engine' => 'codex', 'stopPercent' => 60,  // clients stop when the studio's connection has spent so much of any of its periods
 *     ]]]
 *
 * Every number is optional; the units on the account are always asked.
 *
 * Several runs of a service work at once, so what is left when a run begins ({left, why}) does not hold the bound: an executor that knows how (`ask`) takes every picture
 * before it is made and gives it back when it has not come out (ask()), under one lock for all clients. The journal of it, TABLE, is what the day is counted by; it keeps the
 * refusals too, each with its reason. A run of an executor that does not ask is counted by cms_ai_run.images when it ends.
 *
 * The first site the studio pays for (cms_ai_run.free) has a number of pictures and of builds a day of its own: neither counted nor held here.
 */
final class ClientPictures
{
    public const TABLE = '{{%cms_ai_picture}}';
    private const LOCK = 'cms-ai-client-pictures';
    private const WAIT = 'Создать картинку сейчас не получилось. Повторите чуть позже.';

    /** @return array{left:int,why:string,ask?:bool}|null null — nothing to say: an employee's run, one the studio pays for, or no accounting and no numbers */
    public static function forRun(array $run, ?int $now = null): ?array
    {
        if (!self::counted($run)) {
            return null;
        }
        $least = self::least($run, $now ?? time());
        return $least === null ? null : ['left' => max(0, $least['left']), 'why' => $least['why']] + (self::journal() ? ['ask' => true] : []);
    }

    /**
     * The executor before a picture ({take: token}) and after one that has not come out ({back: token}); a repeated question gets the same answer.
     *
     * @return array{granted?:bool,why?:string,back?:bool}
     */
    public static function ask(array $run, array $data, ?int $now = null): array
    {
        $db = Yii::$app->db;
        $token = $data['take'] ?? $data['back'] ?? null;
        if (!is_string($token) || !preg_match('/^[0-9a-f]{16}$/D', $token)) {
            throw new BadRequestHttpException();
        }
        if (isset($data['back'])) {
            $db->createCommand()->update(self::TABLE, ['state' => 'back'], ['run_id' => $run['id'], 'token' => $token, 'state' => 'taken'])->execute();
            return ['back' => true];
        }
        if (!self::counted($run) || !self::journal()) {
            return ['granted' => true];
        }
        $now ??= time();
        if (!(int)$db->createCommand('SELECT GET_LOCK(:n, 10)', [':n' => self::LOCK])->queryScalar()) {
            return ['granted' => false, 'why' => self::WAIT];
        }
        try {
            $before = (new Query())->from(self::TABLE)->where(['run_id' => $run['id'], 'token' => $token])->select('state')->scalar();
            if ($before === 'taken') {
                return ['granted' => true];
            }
            $least = self::least($run, $now);
            $granted = $least === null || $least['left'] > 0;
            $db->createCommand()->upsert(self::TABLE, ['run_id' => (int)$run['id'], 'token' => $token, 'space_deal_id' => (int)Space::of($run), 'created_by' => (int)$run['created_by'],
                'state' => $granted ? 'taken' : 'refused', 'reason' => $granted ? null : $least['reason'], 'created_at' => $now])->execute();
            return $granted ? ['granted' => true] : ['granted' => false, 'why' => $least['why']];
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => self::LOCK])->queryScalar();
        }
    }

    /** Pictures a day the tariff of the service gives; null — no bound. */
    public static function allowed(?array $account, ?int $now = null): ?int
    {
        $usual = Clients::params()['pictures']['perService'] ?? null;
        return ClientTariff::number('pictures', $account, is_numeric($usual) ? max(0, (int)$usual) : null, $now);
    }

    /** Pictures made for clients today: by one person, by a service or by all; the ones the studio has paid for apart. */
    public static function made(?int $user, ?int $now = null, ?int $deal = null): int
    {
        $since = self::day($now ?? time());
        $runs = (new Query())->from(['r' => ChatApi::RUN])->where(['r.kind' => null, 'r.free' => null])->andWhere(['not', ['r.space_deal_id' => null]])
            ->andFilterWhere(['r.created_by' => $user, 'r.space_deal_id' => $deal])->andWhere(['>=', 'r.finished_at', $since]);
        if (!self::journal()) {
            return (int)$runs->sum('r.images');
        }
        $asked = (new Query())->from(['p' => self::TABLE])->where('p.run_id = r.id');
        return (int)$runs->andWhere(['not exists', $asked])->sum('r.images')
            + (int)(new Query())->from(self::TABLE)->where(['state' => 'taken'])->andWhere(['>=', 'created_at', $since])->andFilterWhere(['created_by' => $user, 'space_deal_id' => $deal])->count();
    }

    private static function counted(array $run): bool
    {
        return Space::of($run) !== null && ($run['free'] ?? null) === null;
    }

    /** The narrowest of the bounds. @return array{left:int,why:string,reason:string}|null */
    private static function least(array $run, int $now): ?array
    {
        $set = (array)(Clients::params()['pictures'] ?? []);
        $deal = (int)Space::of($run);
        $account = ClientTariff::account($deal);
        // The day is that of the units (UnitAccount), not of the application's clock.
        $again = 'завтра в 00:00';
        $bounds = [];
        if (is_numeric($set['perDay'] ?? null)) {
            $bounds[] = ['left' => (int)$set['perDay'] - self::made(null, $now), 'reason' => 'all', 'why' => 'Картинки на сегодня закончились. Снова можно ' . $again . '.'];
        }
        if (($most = self::allowed($account, $now)) !== null) {
            $bounds[] = ['left' => $most - self::made(null, $now, $deal), 'reason' => 'service',
                'why' => 'Предел картинок по вашей услуге на сегодня исчерпан: ' . $most . ' в сутки. Снова можно ' . $again . '.'];
        }
        if (is_numeric($set['perPerson'] ?? null)) {
            $bounds[] = ['left' => (int)$set['perPerson'] - self::made((int)$run['created_by'], $now), 'reason' => 'person',
                'why' => 'Сегодня вы уже создали все картинки, на которые рассчитан день: ' . max(0, (int)$set['perPerson']) . '. Снова можно ' . $again . '.'];
        }
        if (self::busy($set, $now)) {
            $bounds[] = ['left' => 0, 'reason' => 'pause', 'why' => 'Создание картинок сейчас на паузе. Попробуйте позже.'];
        }
        $price = RunUnits::config()['perImage'];
        if ($price > 0 && !empty($run['account_id'])) {
            $balance = (int)(new Query())->from(UnitAccount::ACCOUNT)->where(['id' => $run['account_id']])->select('balance')->scalar();
            // Taken by runs still working: not debited yet.
            $owed = !self::journal() ? 0 : (int)(new Query())->from(['p' => self::TABLE])->innerJoin(['r' => ChatApi::RUN], 'r.id = p.run_id')
                ->where(['p.state' => 'taken', 'r.account_id' => $run['account_id'], 'r.status' => ChatApi::ACTIVE])->count();
            $bounds[] = ['left' => intdiv(max(0, $balance), $price) - $owed, 'reason' => 'units',
                'why' => 'Юнитов на картинку не хватает: на остатке ' . UsageLimits::tokens(max(0, $balance)) . ', а нужно ' . UsageLimits::tokens($price) . ' юнитов.'];
        }
        usort($bounds, static fn(array $a, array $b): int => $a['left'] <=> $b['left']);
        return $bounds[0] ?? null;
    }

    private static function day(int $now): int
    {
        return (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', $now));
    }

    /** Code installed before its migration counts as before. */
    private static function journal(): bool
    {
        return Yii::$app->db->getTableSchema(self::TABLE) !== null;
    }

    /** The studio's connection is closed or has spent its share of a period: the rest is for employees. No figures — nothing is guessed. */
    private static function busy(array $set, int $now): bool
    {
        $engine = is_string($set['engine'] ?? null) ? $set['engine'] : '';
        if ($engine === '') {
            return false;
        }
        return EngineLimits::ban($engine, '', $now) !== null || (is_numeric($set['stopPercent'] ?? null) && EngineLimits::spent($engine, $now) >= (float)$set['stopPercent']);
    }
}
