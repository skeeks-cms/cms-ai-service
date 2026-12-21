<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\console;

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\RunUnits;
use skeeks\cms\ai\service\UnitAccount;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;

/**
 * Units of SkeekS AI (platform-plan crm/ai-units.md, steps У2-1, У2-2).
 *
 *   php yii cms-ai-units/recalc            closed runs without units: what they would get, nothing changes (a dry run)
 *   php yii cms-ai-units/recalc --apply    writes units and units_basis of those runs (RunUnits, current rates)
 *   php yii cms-ai-units/recalc --all      every closed run, also those with units (after a rate in the catalog was
 *                                          fixed); with --apply rewrites them. The journal of accounts is never touched:
 *                                          a debit keeps the rates it was counted by.
 *   php yii cms-ai-units/check             every account: the sum of its journal equals its balance and the balance
 *                                          after its last entry; exit code 1 when one does not add up.
 *
 * A repeated recalc gives the same numbers: the calculation reads only the run, its events and the catalog.
 */
final class UnitsController extends Controller
{
    /** @var bool write the units (without it — only what would be written) */
    public $apply = false;
    /** @var bool every closed run, not only those without units */
    public $all = false;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'recalc' ? ['apply', 'all'] : []);
    }

    public function actionRecalc(): int
    {
        $query = (new Query())->from(ChatApi::RUN)->where(['not in', 'status', ChatApi::ACTIVE])->orderBy('id');
        if (!$this->all) {
            $query->andWhere(['units_basis' => null]);
        }
        $this->stdout(($this->apply ? 'Пересчёт' : 'Пробный прогон (ничего не меняется; для записи добавьте --apply)') . "\n");
        $count = $changed = 0;
        $bases = [];
        $total = 0;
        foreach ($query->batch(500) as $runs) {
            foreach ($runs as $run) {
                $result = RunUnits::calculate($run, RunUnits::facts($run));
                $count++;
                $bases[$result['basis']] = ($bases[$result['basis']] ?? 0) + 1;
                $total += (int)$result['units'];
                $units = $run['units'] === null ? null : (int)$run['units'];
                if ($units === $result['units'] && $run['units_basis'] === $result['basis']) {
                    continue;
                }
                $changed++;
                if ($this->apply) {
                    Yii::$app->db->createCommand()->update(ChatApi::RUN, ['units' => $result['units'], 'units_basis' => $result['basis']],
                        ['id' => $run['id']])->execute();
                }
            }
        }
        ksort($bases);
        $parts = [];
        foreach ($bases as $basis => $n) {
            $parts[] = "$basis: $n";
        }
        $this->stdout("Поручений: $count, " . ($this->apply ? 'изменено' : 'изменится') . ": $changed, юнитов всего: $total"
            . ($parts ? ' (' . implode(', ', $parts) . ')' : '') . "\n");
        return ExitCode::OK;
    }

    public function actionCheck(): int
    {
        $bad = UnitAccount::reconcile();
        $accounts = (int)(new Query())->from(UnitAccount::ACCOUNT)->count();
        foreach ($bad as $row) {
            $this->stderr("Счёт {$row['id']}: остаток {$row['balance']}, сумма журнала {$row['sum']}, остаток после последней записи {$row['last']}\n");
        }
        $this->stdout($bad ? 'Не сходится счетов: ' . count($bad) . " из $accounts.\n" : "Сходится: счетов $accounts.\n");
        return $bad ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }
}
