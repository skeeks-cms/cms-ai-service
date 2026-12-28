<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use yii\db\Query;

/**
 * How many pictures a run of a client may make. Everybody's pictures are made by one generator of the executor with the studio's own connection
 * (skeeks-ai-runner, «Картинки»), whatever model leads the chat; its limit is common with employees. A client pays for a picture in units
 * (RunUnits, perImage), which protects neither that limit nor him from a debt: an order is taken with any balance above zero.
 *
 *     'cmsAi' => ['client' => ['pictures' => [
 *         'perDay' => 60,        // all clients together, a day of the CRM
 *         'perPerson' => 10,     // one person, whatever services he works in
 *         'engine' => 'codex', 'stopPercent' => 60,  // clients stop when the studio's connection has spent so much of any of its periods
 *     ]]]
 *
 * Every number is optional; the units on the account are always asked. The least of them goes to the executor when a run begins ({left, why});
 * the rest of the order is done without the picture. Pictures of a run still working are not known here: with several places for clients the
 * numbers may be overstepped by what those are making.
 *
 * The first site the studio pays for (cms_ai_run.free) has a number of pictures and of builds a day of its own: neither counted nor held here.
 */
final class ClientPictures
{
    /** @return array{left:int,why:string}|null null — nothing to say: an employee's run, one the studio pays for, or no accounting and no numbers */
    public static function forRun(array $run, ?int $now = null): ?array
    {
        if (Space::of($run) === null || ($run['free'] ?? null) !== null) {
            return null;
        }
        $now ??= time();
        $set = (array)(Clients::params()['pictures'] ?? []);
        $bounds = [];
        if (is_numeric($set['perDay'] ?? null)) {
            $bounds[] = [(int)$set['perDay'] - self::made(null, $now), 'Картинки на сегодня закончились, завтра их снова можно создавать.'];
        }
        if (is_numeric($set['perPerson'] ?? null)) {
            $bounds[] = [(int)$set['perPerson'] - self::made((int)$run['created_by'], $now), 'Сегодня вы уже создали все картинки, на которые рассчитан день: ' . max(0, (int)$set['perPerson']) . '. Завтра можно продолжить.'];
        }
        if (self::busy($set, $now)) {
            $bounds[] = [0, 'Создание картинок сейчас на паузе. Попробуйте позже.'];
        }
        $price = RunUnits::config()['perImage'];
        if ($price > 0 && !empty($run['account_id'])) {
            $balance = (int)(new Query())->from(UnitAccount::ACCOUNT)->where(['id' => $run['account_id']])->select('balance')->scalar();
            $bounds[] = [intdiv(max(0, $balance), $price), 'Юнитов на картинку не хватает: на остатке ' . UsageLimits::tokens(max(0, $balance)) . ', а нужно ' . UsageLimits::tokens($price) . ' юнитов.'];
        }
        if (!$bounds) {
            return null;
        }
        usort($bounds, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        return ['left' => max(0, $bounds[0][0]), 'why' => $bounds[0][1]];
    }

    /** Pictures made for clients today, by one person or by all; the ones the studio has paid for apart. */
    public static function made(?int $user, ?int $now = null): int
    {
        $since = (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', $now ?? time()));
        return (int)(new Query())->from(ChatApi::RUN)->where(['kind' => null, 'free' => null])->andWhere(['not', ['space_deal_id' => null]])
            ->andFilterWhere(['created_by' => $user])->andWhere(['>=', 'finished_at', $since])->sum('images');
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
