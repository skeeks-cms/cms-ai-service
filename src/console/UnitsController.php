<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\console;

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientCleanup;
use skeeks\cms\ai\service\ClientStorage;
use skeeks\cms\ai\service\RunUnits;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitMaintenance;
use skeeks\cms\models\CmsDealType;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;

/**
 * Units of SkeekS AI (platform-plan crm/ai-units.md, steps У2-1, У2-2, У2-4).
 *
 *   php yii cms-ai-units/recalc            closed runs without units: what they would get, nothing changes (a dry run)
 *   php yii cms-ai-units/recalc --apply    writes units and units_basis of those runs (RunUnits, current rates)
 *   php yii cms-ai-units/recalc --all      every closed run, also those with units (after a rate in the catalog was
 *                                          fixed); with --apply rewrites them. The journal of accounts is never touched:
 *                                          a debit keeps the rates it was counted by.
 *   php yii cms-ai-units/check             every account: the sum of its journal equals its balance and the balance
 *                                          after its last entry; exit code 1 when one does not add up.
 *   php yii cms-ai-units/maintain          the scheduled pass by hand (UnitMaintenance, job cms-ai.units): burns the
 *                                          terms that are over, gives the warnings that are due.
 *   php yii cms-ai-units/deal-type         the service type «SkeekS AI»: gives the code `skeeks-ai` to the type found by the
 *                                          name cmsAi.units.dealType, or creates the type.
 *
 *   php yii cms-ai-units/cleanup           services whose term ends or is over: what of theirs would be deleted and when (ClientCleanup); changes nothing.
 *   php yii cms-ai-units/cleanup --release=<service>   a held one is let go: the files are not needed in the client's other service.
 *
 * A repeated recalc gives the same numbers: the calculation reads only the run, its events and the catalog.
 */
final class UnitsController extends Controller
{
    /** @var bool write the units (without it — only what would be written) */
    public $apply = false;
    /** @var bool every closed run, not only those without units */
    public $all = false;
    /** @var int the service an employee lets go (cleanup) */
    public $release = 0;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['recalc' => ['apply', 'all'], 'cleanup' => ['release']][$actionID] ?? []);
    }

    public function actionCleanup(): int
    {
        if ((int)$this->release > 0) {
            $done = ClientCleanup::release((int)$this->release);
            $this->stdout($done ? "Услуга №{$this->release}: удаление больше не задерживается.\n" : "Срок услуги №{$this->release} не закончился.\n");
            return $done ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
        }
        $since = ClientCleanup::since();
        $this->stdout($since === null ? "Автоматическое удаление ВЫКЛЮЧЕНО. Ниже — что было бы, если включить его сегодня.\n" : 'Автоматическое удаление включено с ' . UnitAccount::format('d.m.Y', $since) . ".\n");
        $steps = ['before' => 'предупредить об окончании', 'ended' => 'сообщить об окончании', 'last' => 'последнее предупреждение', 'delete' => 'УДАЛИТЬ', 'wait' => 'ждать', 'held' => 'решает сотрудник', 'kept' => 'не трогать'];
        $plan = ClientCleanup::plan();
        foreach ($plan as $item) {
            $this->stdout('№' . $item['deal'] . ' «' . $item['name'] . '»: срок до ' . UnitAccount::format('d.m.Y', $item['end']) . ', хранить до ' . UnitAccount::format('d.m.Y', $item['due']) . '; чатов ' . $item['chats']
                . ', проектов ' . $item['projects'] . ', ' . ClientStorage::size($item['bytes']) . '; писем ' . $item['people'] . '; сейчас: ' . $steps[$item['step']] . ($item['why'] !== null ? ' — ' . $item['why'] : '') . "\n");
        }
        $this->stdout($plan ? 'Услуг: ' . count($plan) . "\n" : "Услуг с закончившимся или подходящим к концу сроком и данными нет.\n");
        return ExitCode::OK;
    }

    public function actionRecalc(): int
    {
        $query = (new Query())->from(ChatApi::RUN)->where(['not in', 'status', ChatApi::ACTIVE])->andWhere(['kind' => null])->orderBy('id');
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

    public function actionMaintain(): int
    {
        $summary = UnitMaintenance::run(null, function (string $level, string $message, array $data): void {
            $this->stdout(($level === 'warning' ? 'Внимание: ' : '') . $message . ' (счёт ' . ($data['account'] ?? '—') . ")\n");
        });
        $this->stdout("Сгорело счетов: {$summary['burned']}, ждут поручений: {$summary['waiting']}, предупреждений: {$summary['warned']}, "
            . "уведомлений: {$summary['notified']}, ошибок: {$summary['failed']}.\n");
        return $summary['failed'] ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    public function actionDealType(): int
    {
        $existed = UnitCrm::dealTypeId() !== null;
        $id = UnitCrm::dealTypeId(true);
        $name = CmsDealType::find()->andWhere(['id' => $id])->select('name')->scalar();
        $this->stdout(($existed ? 'Тип услуги уже есть' : 'Создан тип услуги') . " «{$name}» №$id"
            . (UnitCrm::hasTypeCodes() ? ', код ' . UnitCrm::DEAL_TYPE_CODE : ', без кода: skeeks/cms ещё не хранит коды типов, тип ищется по названию') . ".\n");
        return ExitCode::OK;
    }
}
