<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\backend\actions\BackendModelAction;
use skeeks\cms\backend\actions\BackendModelUpdateAction;
use skeeks\cms\backend\helpers\BackendUrlHelper;
use skeeks\cms\backend\widgets\BackendSurfaceWidget;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\widgets\admin\CrmContactBlockWidget;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\TextareaField;
use skeeks\yii2\form\fields\TextField;
use skeeks\yii2\form\fields\WidgetField;
use Yii;
use yii\base\Event;
use yii\db\Query;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\web\Response;

/**
 * The unit account in the service card (step У2-4; platform-plan crm/ai-units.md, 5.4 and 6.3).
 *
 * Every window is a hidden action of the services section (AdminCmsDealController) added through its `actionsMap`
 * (UnitCrmBootstrap): it opens only a service the employee sees (ManagerScopedModel → 404) and only for who may act
 * on the service (UnitCrm::canManage — the accessCallback replaces the section's own check, so it repeats it). The
 * operations are UnitForm scenarios; the block is a card block (CrmCardBlocksWidget::EVENT_BLOCKS, POSITION_MAIN).
 */
final class UnitCrmActions
{
    public const JOURNAL = 'ai-units';
    public const PREVIEW = 'ai-units-preview';
    public const WINDOWS = [
        UnitForm::CONNECT => 'ai-units-connect',
        UnitForm::GRANT => 'ai-units-grant',
        UnitForm::TOPUP => 'ai-units-topup',
        UnitForm::ADJUST => 'ai-units-adjust',
        UnitForm::REFUND => 'ai-units-refund',
        UnitForm::BIND => 'ai-units-bind',
        UnitForm::UNBIND => 'ai-units-unbind',
    ];
    private const TITLES = [
        UnitForm::CONNECT => ['Подключить SkeekS AI', 'SkeekS AI подключён'],
        UnitForm::GRANT => ['Начислить юниты', 'Юниты начислены'],
        UnitForm::TOPUP => ['Докупить юниты', 'Юниты докуплены'],
        UnitForm::ADJUST => ['Корректировка юнитов', 'Корректировка записана'],
        UnitForm::REFUND => ['Вернуть юниты за поручение', 'Юниты возвращены'],
        UnitForm::BIND => ['Привязать проект', 'Проект привязан'],
        UnitForm::UNBIND => ['Отвязать проект', 'Проект отвязан'],
    ];
    private const RECENT = 6;
    private const PAGE = 50;

    /** The actions to merge into AdminCmsDealController::$actionsMap. */
    public static function actionsMap(): array
    {
        $map = [];
        foreach (self::WINDOWS as $scenario => $id) {
            $map[$id] = self::window($scenario);
        }
        $map[self::PREVIEW] = [
            'class' => BackendModelAction::class,
            'name' => 'Итог начисления',
            'isVisible' => false,
            'accessCallback' => static fn($action) => self::allowed($action, true),
            'callback' => [self::class, 'preview'],
        ];
        $map[self::JOURNAL] = [
            'class' => BackendModelAction::class,
            'name' => 'SkeekS AI',
            'icon' => 'fas fa-coins',
            'priority' => 380,
            'accessCallback' => static fn($action) => self::allowed($action, true),
            'callback' => [self::class, 'journal'],
        ];
        // The column of the services list: the balance and the term of a service with an account.
        $map['index'] = ['grid' => [
            // Merged before the section's own list: these keep their places, the column goes after the name.
            'visibleColumns' => ['checkbox', 'actions', 'customName', 'aiUnits'],
            'columns' => ['aiUnits' => ['format' => 'raw', 'label' => 'SkeekS AI', 'value' => [self::class, 'column']]],
        ]];
        return $map;
    }

    /** The account's actions are allowed: the service is the employee's, and the account exists ($account) or not. */
    public static function allowed($action, ?bool $account): bool
    {
        $deal = $action->controller->model ?? null;
        if (!$deal instanceof CmsDeal || !UnitCrm::ready() || !UnitCrm::canManage($deal)) {
            return false;
        }
        $exists = UnitCrm::account((int)$deal->id) !== null;
        if ($account === false) {
            return !$exists && UnitCrm::isAiDeal($deal);
        }
        return $account === null || $exists;
    }

    private static function window(string $scenario): array
    {
        return [
            'class' => BackendModelUpdateAction::class,
            'name' => self::TITLES[$scenario][0],
            'isVisible' => false,
            'size' => BackendModelUpdateAction::SIZE_SMALL,
            'buttons' => ['save'],
            'successMessage' => self::TITLES[$scenario][1],
            'accessCallback' => static fn($action) => self::allowed($action, $scenario === UnitForm::CONNECT ? false : true),
            'fields' => static fn($action) => self::fields($action->formModels['units']),
            'on initFormModels' => static function (Event $event) use ($scenario) {
                $form = new UnitForm(['scenario' => $scenario, 'deal' => $event->sender->model]);
                $request = Yii::$app->request;
                if ($scenario === UnitForm::REFUND) {
                    $form->run_id = (int)$request->get('run');
                } elseif ($scenario === UnitForm::UNBIND) {
                    $form->site_id = (int)$request->get('site');
                }
                $event->sender->formModels = ['units' => $form];
            },
            // Only a submit validates: the validation of the form does the operation (UnitForm::afterValidate).
            'on beforeValidate' => static function (Event $event) {
                $event->sender->formModels['units']->commit = true;
            },
            'on beforeSave' => static function (Event $event) {
                $event->sender->isSaveFormModels = false;
            },
        ];
    }

    /** Fields of a window by the operation. */
    public static function fields(UnitForm $form): array
    {
        $note = static fn(string $html) => ['class' => HtmlBlock::class, 'content' => Html::tag('div', $html, ['class' => 'col-12'])];
        $account = $form->account();
        $state = $account ? UnitCrm::summary($account) : null;
        $now = Html::tag('p', $state ? 'Сейчас: остаток ' . Html::encode(UnitCrm::units($state['balance'])) . ' юнитов, срок '
            . Html::encode(UnitCrm::termText($state['termEnd'])) . '.' : '', ['class' => 'text-muted']);
        // The key of the form: a hidden input without a label (HiddenField would render one).
        $key = [['class' => HtmlBlock::class, 'content' => Html::activeHiddenInput($form, 'form_key')]];
        $bills = $form->bills();
        $bill = ['units.bill_id' => ['class' => SelectField::class, 'items' => $bills,
            'hint' => $bills ? 'Необязательно: счёт этой услуги, по которому оплачены юниты.' : 'У услуги нет счетов — можно оставить пустым.']];
        $comment = static fn(string $hint) => ['units.comment' => ['class' => TextareaField::class, 'hint' => $hint]];

        switch ($form->scenario) {
            case UnitForm::CONNECT:
                return [$note(Html::tag('p', 'Будет создан счёт юнитов этой услуги — пустой, без юнитов. Затем начислите юниты по тарифу '
                    . 'и привяжите проект, который тратит юниты.'))];
            case UnitForm::GRANT:
                $tariffs = [];
                foreach (UnitCrm::tariffs() as $code => $tariff) {
                    $tariffs[$code] = $tariff['name'] . ' — ' . UnitCrm::units($tariff['units']) . ' юнитов на '
                        . $tariff['days'] . ' ' . UnitCrm::plural($tariff['days'], 'день', 'дня', 'дней')
                        . ($tariff['price'] !== null ? ', ' . number_format($tariff['price'], 0, ',', ' ') . ' ₽' : '');
                }
                self::registerPreview($form);
                return array_merge($key, [
                    $note($now),
                    'units.tariff' => ['class' => SelectField::class, 'items' => $tariffs, 'nullLabel' => 'Свой объём',
                        'hint' => $tariffs ? 'Тариф подставляет объём и срок.' : 'Тарифы не заданы в параметрах проекта (cmsAi.units.tariffs): укажите объём и дату.'],
                    'units.units' => ['class' => TextField::class, 'hint' => 'Пусто — объём тарифа. 10 000 000 = 10 млн юнитов (1 млн = 1 $ по цене API).'],
                    'units.end_date' => self::dateField('Пусто — по тарифу: от текущей даты окончания, пока срок идёт и остаток переносится, иначе от сегодня.'),
                    'units.remainder' => ['class' => SelectField::class, 'items' => UnitCrm::REMAINDER_NAMES, 'allowNull' => false,
                        'hint' => 'Действует, когда срок ещё идёт и остаток положительный. Долг гасится начислением.'],
                ], $bill, $comment('Необязательно.'), [
                    // An information block of the admin theme, not an error: its info alert is the accent colour (pink, like an
                    // error); the default one is neutral in both themes (--sx-alert-default-*). Red stays for validation errors.
                    $note(Html::tag('div', Html::encode((string)$form->grantSummary()), ['id' => 'sx-ai-units-summary', 'class' => 'alert alert-default', 'role' => 'status'])),
                ]);
            case UnitForm::TOPUP:
                return array_merge($key, [$note($now . Html::tag('p', 'Докупка увеличивает остаток в текущем сроке; срок услуги не меняется, '
                        . 'докупленное сгорает вместе с пакетом.')),
                    'units.units' => ['class' => TextField::class, 'hint' => '10 000 000 = 10 млн юнитов.'],
                ], $bill, $comment('Необязательно.'));
            case UnitForm::ADJUST:
                return array_merge($key, [$note($now),
                    'units.amount' => ['class' => TextField::class, 'hint' => 'Со знаком минус — убавить, например -500 000.'],
                ], $comment('Обязательно: причина корректировки видна в журнале.'));
            case UnitForm::REFUND:
                $debit = $form->runDebit();
                $refunded = $form->runRefunded();
                $text = $debit
                    ? 'За поручение №' . (int)$form->run_id . ' списано ' . UnitCrm::units(-(int)$debit['amount']) . ' юнитов ('
                        . UnitAccount::format('d.m.Y H:i', (int)$debit['created_at']) . ').' . ($refunded ? ' Уже возвращено ' . UnitCrm::units((int)$refunded['amount']) . '.' : '')
                    : 'За поручение №' . (int)$form->run_id . ' юниты с этой услуги не списывались.';
                return array_merge([$note(Html::tag('p', Html::encode($text))),
                    'units.amount' => ['class' => TextField::class, 'hint' => 'Пусто — вернуть всё списанное. Не больше списанного.'],
                ], $comment('Обязательно: почему возвращаем.'));
            case UnitForm::BIND:
                $bound = [];
                foreach ((new Query())->from(UnitAccount::PROJECT)->select(['site_id', 'account_id'])->all() as $row) {
                    $bound[(int)$row['site_id']] = (int)$row['account_id'];
                }
                $items = [];
                foreach (UnitCrm::siteNames() as $id => $name) {
                    $items[$id] = $name . (isset($bound[$id]) ? ($account && $bound[$id] === (int)$account['id'] ? ' — уже привязан' : ' — тратит другую услугу') : '');
                }
                return [$note(Html::tag('p', 'Проект (сайт установки) тратит юниты этой услуги: новые чаты проекта получают этот счёт. '
                    . 'Проект тратит юниты только одной услуги.')),
                    'units.site_id' => ['class' => SelectField::class, 'items' => $items, 'allowNull' => false],
                ];
            case UnitForm::UNBIND:
                $name = UnitCrm::siteNames()[(int)$form->site_id] ?? ('№' . (int)$form->site_id);
                return [$note(Html::tag('p', 'Проект «' . Html::encode($name) . '» перестанет тратить юниты этой услуги. Чаты, начатые раньше, '
                    . 'продолжат тратить её юниты; новые чаты проекта не примут поручений, пока проект не привязан к другой услуге.'))];
        }
        return [];
    }

    private static function dateField(string $hint): array
    {
        $widget = 'skeeks\cms\widgets\formInputs\datetime\DateTimeInputWidget';
        if (!class_exists($widget)) {
            return ['class' => TextField::class, 'hint' => $hint . ' Формат: ГГГГ-ММ-ДД.'];
        }
        return ['class' => WidgetField::class, 'widgetClass' => $widget, 'hint' => $hint,
            'widgetConfig' => ['type' => 'date', 'saveFormat' => 'php:Y-m-d', 'min' => 'today',
                'quickOptions' => ['monthEnd' => 'В конце месяца'], 'placeholder' => 'По тарифу']];
    }

    /** The words of a grant while the form is filled: the server counts them (UnitCrm::grantSummary), the form shows. */
    private static function registerPreview(UnitForm $form): void
    {
        $url = (string)BackendUrlHelper::createByParams([UnitCrm::DEAL_ROUTE . '/' . self::PREVIEW, 'pk' => (int)$form->deal->id])->url;
        $js = 'sx.aiUnitsPreview = ' . Json::encode(['url' => $url]) . ';' . <<<'JS'
(function () {
    var box = document.getElementById('sx-ai-units-summary');
    if (!box) { return; }
    var form = box.closest('form'), last = null, timer = null;
    var query = function () {
        var data = new URLSearchParams();
        ['tariff', 'units', 'end_date', 'remainder'].forEach(function (name) {
            var input = form.querySelector('[name="AiUnits[' + name + ']"]');
            data.append('AiUnits[' + name + ']', input ? input.value : '');
        });
        return data.toString();
    };
    var refresh = function () {
        var q = query();
        if (q === last) { return; }
        last = q;
        fetch(sx.aiUnitsPreview.url + (sx.aiUnitsPreview.url.indexOf('?') < 0 ? '?' : '&') + q, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) { return r.json(); })
            .then(function (d) { box.textContent = d.text || 'Выберите тариф или укажите объём и дату окончания.'; })
            .catch(function () {});
    };
    form.addEventListener('change', function () { clearTimeout(timer); timer = setTimeout(refresh, 150); });
    form.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(refresh, 300); });
    // The date field writes its hidden input without an event: compare the values now and then.
    setInterval(refresh, 800);
    refresh();
})();
JS;
        Yii::$app->view->registerJs($js);
    }

    /** JSON for the grant form: the words of the grant by the current values. */
    public static function preview(BackendModelAction $action)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $form = new UnitForm(['scenario' => UnitForm::GRANT, 'deal' => $action->controller->model]);
        $form->load(Yii::$app->request->get());
        if (!in_array($form->remainder, UnitAccount::REMAINDER, true)) {
            $form->remainder = 'cap';
        }
        return ['text' => $form->validate(['tariff', 'units', 'end_date']) ? $form->grantSummary() : implode(' ', $form->getFirstErrors())];
    }

    /**
     * The block «SkeekS AI» of the service card: for a service with an account, or of the type «SkeekS AI» without one
     * («Подключить»). Nothing for who may not act on the service.
     */
    public static function block(CmsDeal $deal): string
    {
        if (!UnitCrm::ready() || !UnitCrm::canManage($deal)) {
            return '';
        }
        $account = UnitCrm::account((int)$deal->id);
        if (!$account && !UnitCrm::isAiDeal($deal)) {
            return '';
        }
        $view = Yii::$app->view;
        \skeeks\cms\assets\admin\CrmContactsAsset::register($view);
        \skeeks\cms\backend\widgets\assets\ControllerActionsWidgetAsset::register($view);

        if (!$account) {
            $rows = Html::tag('div', 'SkeekS AI в этой услуге ещё не подключён: нет счёта юнитов.', ['class' => 'sx-contact-empty'])
                . self::add('plus', 'Подключить SkeekS AI', $deal, UnitForm::CONNECT);
            return self::surface($rows);
        }

        $now = time();
        $state = UnitCrm::summary($account, $now);
        $rows = '';
        // The balance, the debt and the warnings.
        $empty = $state['balance'] === 0 && $state['granted'] === 0;
        $tone = $state['debt'] > 0 || $state['expired'] ? 'danger' : ($state['low'] || $empty ? 'warning' : 'success');
        $status = $state['debt'] > 0 ? 'Перерасход' : ($state['expired'] ? 'Срок закончился'
            : ($empty ? 'Юниты не начислены' : ($state['low'] ? 'Мало юнитов' : 'Действует')));
        $rows .= self::row('database', 'Остаток', $state['debt'] > 0 ? '−' . UnitCrm::units($state['debt']) . ' юнитов (долг)' : UnitCrm::units($state['balance']) . ' юнитов',
            $state['debt'] > 0 ? 'Следующее начисление сначала погасит долг.' : null,
            Html::tag('span', Html::encode($status), ['class' => 'sx-status sx-status--' . $tone]));
        $rows .= self::row('clock', 'Срок', UnitCrm::termText($state['termEnd'], $now),
            $state['tariff'] !== null ? 'Тариф: ' . $state['tariff'] : 'Тариф не указан');
        // Granted and spent in the term, with a bar.
        if ($state['granted'] > 0 || $state['spent'] > 0) {
            $share = $state['granted'] > 0 ? min(100, (int)round($state['spent'] * 100 / $state['granted'])) : 100;
            $bar = Html::tag('meter', $share . ' %', ['value' => $share, 'min' => 0, 'max' => 100, 'low' => 100 - (int)round(UnitCrm::warnShare() * 100),
                'high' => 99, 'optimum' => 0, 'style' => 'display:block;width:100%;margin-top:4px;',
                'title' => 'Израсходовано ' . $share . ' % начисленного в сроке']);
            $rows .= self::row('tasks', 'В этом сроке', 'Начислено ' . UnitCrm::units($state['granted']) . ', израсходовано ' . UnitCrm::units($state['spent']),
                $state['termStart'] ? 'С ' . UnitAccount::format('d.m.Y', $state['termStart']) : null, '', $bar);
        }
        foreach (self::warnings($state, $now) as $warning) {
            $rows .= self::row('bell', 'Предупреждение', $warning, null);
        }
        // Spending by projects, people, connections and models in the term.
        $parts = UnitCrm::breakdown((int)$account['id'], $state['termStart']);
        foreach (['projects' => ['folder', 'По проектам'], 'people' => ['users', 'По людям'], 'models' => ['server', 'По подключениям и моделям']] as $key => [$icon, $label]) {
            if ($parts[$key]) {
                $rows .= self::row($icon, $label, self::top($parts[$key], max(1, $state['spent'])), null);
            }
        }
        // Projects of the account.
        $sites = UnitCrm::siteNames();
        foreach ($state['projects'] as $site) {
            $rows .= self::row('globe', 'Проект', $sites[$site] ?? 'Проект №' . $site, 'Новые чаты проекта тратят юниты этой услуги',
                CrmContactBlockWidget::iconButton('close', 'Отвязать проект', ['onclick' => self::open($deal, UnitForm::UNBIND, ['site' => $site])]));
        }
        if (!$state['projects']) {
            $rows .= Html::tag('div', 'Проектов нет: никто не тратит юниты этой услуги. Привяжите проект.', ['class' => 'sx-contact-empty']);
        }
        // The last entries of the journal.
        $entries = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => (int)$account['id']])->orderBy(['id' => SORT_DESC])->limit(self::RECENT)->all();
        $names = UnitCrm::userNames(array_merge(array_column($entries, 'user_id'), array_column($entries, 'created_by')));
        foreach ($entries as $entry) {
            $rows .= self::entryRow($deal, $entry, $names, $sites);
        }
        $count = (int)(new Query())->from(UnitAccount::ENTRY)->where(['account_id' => (int)$account['id']])->count();
        if (!$entries) {
            $rows .= Html::tag('div', 'Записей в журнале пока нет', ['class' => 'sx-contact-empty']);
        } else {
            $journal = (string)BackendUrlHelper::createByParams([UnitCrm::DEAL_ROUTE . '/' . self::JOURNAL, 'pk' => (int)$deal->id])->url;
            $rows .= Html::a(Html::encode('Весь журнал (' . $count . ')'), $journal, ['class' => 'sx-contact-empty', 'data-pjax' => '0']);
        }
        $rows .= self::add('plus', 'Начислить юниты', $deal, UnitForm::GRANT)
            . self::add('plus', 'Докупить', $deal, UnitForm::TOPUP)
            . self::add('edit', 'Корректировка', $deal, UnitForm::ADJUST)
            . self::add('link', 'Привязать проект', $deal, UnitForm::BIND);
        return self::surface($rows);
    }

    /** Warnings the card shows: due ones and the marks given by the scheduled pass. */
    private static function warnings(array $state, int $now): array
    {
        $result = [];
        if ($state['low']) {
            $result[] = ($state['debt'] > 0 ? 'Юниты закончились.' : 'Осталось меньше ' . round(UnitCrm::warnShare() * 100) . ' % начисленного.')
                . ($state['warnedAt'] ? ' Ответственный предупреждён ' . UnitAccount::format('d.m.Y H:i', $state['warnedAt']) . '.' : ' Предупреждение уйдёт при ближайшей проверке.');
        }
        if ($state['expiring']) {
            $result[] = 'Срок заканчивается ' . UnitCrm::date((int)$state['termEnd'], $now) . ($state['balance'] > 0 ? ', остаток сгорит.' : '.')
                . ($state['expiryWarnedAt'] ? ' Ответственный предупреждён ' . UnitAccount::format('d.m.Y H:i', $state['expiryWarnedAt']) . '.' : ' Предупреждение уйдёт при ближайшей проверке.');
        }
        if ($state['expired'] && $state['balance'] > 0) {
            $result[] = 'Срок закончился, остаток сгорит при ближайшей проверке (после поручений, которые ещё выполняются).';
        }
        return $result;
    }

    private static function top(array $rows, int $total, int $limit = 4): string
    {
        $parts = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $parts[] = $row['label'] . ' — ' . UnitCrm::units($row['units']) . ' (' . max(0, (int)round($row['units'] * 100 / $total)) . ' %)';
        }
        if (count($rows) > $limit) {
            $parts[] = 'ещё ' . (count($rows) - $limit);
        }
        return implode(' · ', $parts);
    }

    private static function entryRow(CmsDeal $deal, array $entry, array $names, array $sites): string
    {
        $kind = UnitCrm::KIND_NAMES[$entry['kind']] ?? $entry['kind'];
        $amount = (int)$entry['amount'];
        $note = [];
        if ($entry['site_id'] !== null) {
            $note[] = $sites[(int)$entry['site_id']] ?? 'проект №' . $entry['site_id'];
        }
        if ($entry['user_id'] !== null) {
            $note[] = $names[(int)$entry['user_id']] ?? 'сотрудник №' . $entry['user_id'];
        }
        if ($entry['run_id'] !== null) {
            $note[] = 'поручение №' . $entry['run_id'];
        }
        if ($entry['engine'] !== null) {
            $note[] = trim($entry['engine'] . ($entry['model'] ? ' · ' . $entry['model'] : ''));
        }
        if ($entry['basis'] === 'time') {
            $note[] = 'оценка по времени';
        }
        if ($entry['kind'] !== 'debit' && $entry['created_by'] !== null) {
            $note[] = $names[(int)$entry['created_by']] ?? 'сотрудник №' . $entry['created_by'];
        }
        if ($entry['comment'] !== null) {
            $note[] = $entry['comment'];
        }
        $note[] = 'остаток ' . UnitCrm::units((int)$entry['balance_after']);
        $actions = '';
        if ($entry['kind'] === 'debit' && $entry['run_id'] !== null) {
            $actions = CrmContactBlockWidget::iconButton('reply', 'Вернуть юниты за поручение',
                ['onclick' => self::open($deal, UnitForm::REFUND, ['run' => (int)$entry['run_id']])]);
        }
        return self::row($amount < 0 ? 'minus' : 'plus', UnitAccount::format('d.m.Y H:i', (int)$entry['created_at']) . ' · ' . $kind,
            ($amount > 0 ? '+' : '') . UnitCrm::units($amount), implode(' · ', $note), $actions);
    }

    private static function row(string $icon, string $label, string $value, ?string $note, string $actions = '', string $extraHtml = ''): string
    {
        return Html::tag('div',
            Html::tag('span', CrmContactBlockWidget::icon($icon, 16), ['class' => 'sx-contact-icon'])
            . Html::tag('div', Html::tag('span', Html::encode($label), ['class' => 'sx-contact-label'])
                . Html::tag('span', Html::encode($value), ['class' => 'sx-contact-value'])
                . ($note !== null && $note !== '' ? Html::tag('span', Html::encode($note), ['class' => 'sx-contact-note']) : '')
                . $extraHtml, ['class' => 'sx-contact-body'])
            . ($actions !== '' ? Html::tag('div', $actions, ['class' => 'sx-contact-actions']) : ''),
            ['class' => 'sx-contact-row']);
    }

    private static function add(string $icon, string $label, CmsDeal $deal, string $scenario): string
    {
        return Html::a(CrmContactBlockWidget::icon($icon, 16) . ' ' . Html::encode($label), '#', [
            'class' => 'sx-contact-add', 'data-pjax' => '0', 'onclick' => self::open($deal, $scenario),
        ]);
    }

    /** The onclick of a window of the account. */
    public static function open(CmsDeal $deal, string $scenario, array $params = []): string
    {
        $url = (string)BackendUrlHelper::createByParams(array_merge([UnitCrm::DEAL_ROUTE . '/' . self::WINDOWS[$scenario], 'pk' => (int)$deal->id], $params))
            ->enableEmptyLayout()->enableNoActions()->enableNoModelActions()->url;
        return 'new sx.classes.backend.widgets.Action(' . Json::encode(['isOpenNewWindow' => true, 'url' => $url, 'size' => 'small']) . ').go(); return false;';
    }

    private static function surface(string $rows): string
    {
        return BackendSurfaceWidget::widget([
            'title' => 'SkeekS AI', 'titleTag' => 'h2', 'raised' => true, 'responsive' => true,
            'content' => Html::tag('div', $rows, ['class' => 'sx-contact-list']),
        ]);
    }

    /**
     * The tab «SkeekS AI» of the service: the whole journal with filters (kind, project, person, term) and the
     * spending of the chosen term.
     */
    public static function journal(BackendModelAction $action): string
    {
        /** @var CmsDeal $deal */
        $deal = $action->controller->model;
        $account = UnitCrm::account((int)$deal->id);
        $request = Yii::$app->request;
        $terms = UnitCrm::terms((int)$account['id']);
        $kind = (string)$request->get('kind', '');
        $site = (string)$request->get('site', '');
        $user = (string)$request->get('user', '');
        $term = (string)$request->get('term', '');
        $page = max(1, (int)$request->get('page', 1));

        $query = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => (int)$account['id']]);
        if (isset(UnitCrm::KIND_NAMES[$kind])) {
            $query->andWhere(['kind' => $kind]);
        }
        if ($site !== '') {
            $query->andWhere(['site_id' => $site === 'none' ? null : (int)$site]);
        }
        if ($user !== '') {
            $query->andWhere(['or', ['user_id' => (int)$user], ['and', ['user_id' => null], ['created_by' => (int)$user]]]);
        }
        $chosen = $term !== '' && isset($terms[(int)$term]) ? $terms[(int)$term] : null;
        if ($chosen) {
            $query->andWhere(['>=', 'created_at', $chosen['from']])->andFilterWhere(['<', 'created_at', $chosen['to']]);
        }
        $total = (int)(clone $query)->count();
        $entries = $query->orderBy(['id' => SORT_DESC])->offset(($page - 1) * self::PAGE)->limit(self::PAGE)->all();

        $sites = UnitCrm::siteNames();
        $peopleIds = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => (int)$account['id']])
            ->select(['u' => 'COALESCE(user_id, created_by)'])->distinct()->column();
        $names = UnitCrm::userNames(array_merge($peopleIds, array_column($entries, 'user_id'), array_column($entries, 'created_by')));
        $termItems = ['' => 'Все сроки'];
        foreach ($terms as $i => $row) {
            $termItems[$i] = 'С ' . UnitAccount::format('d.m.Y', $row['from']) . ($row['to'] ? ' по ' . UnitAccount::format('d.m.Y', $row['to']) : ' (текущий)')
                . ($row['tariff'] ? ', ' . (UnitCrm::tariffs()[$row['tariff']]['name'] ?? $row['tariff']) : '');
        }
        $siteItems = ['' => 'Все проекты', 'none' => 'Самостоятельные чаты'] + $sites;
        $userItems = ['' => 'Все люди'] + array_intersect_key($names, array_flip(array_map('intval', array_filter($peopleIds))));

        $filters = Html::beginForm('', 'get', ['class' => 'sx-ai-units-filters', 'style' => 'display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:12px;', 'data-pjax' => '0'])
            . self::hiddenParams()
            . Html::dropDownList('kind', $kind, ['' => 'Все записи'] + UnitCrm::KIND_NAMES, ['class' => 'form-control', 'style' => 'width:auto;'])
            . Html::dropDownList('site', $site, $siteItems, ['class' => 'form-control', 'style' => 'width:auto;'])
            . Html::dropDownList('user', $user, $userItems, ['class' => 'form-control', 'style' => 'width:auto;'])
            . Html::dropDownList('term', $term, $termItems, ['class' => 'form-control', 'style' => 'width:auto;'])
            . Html::submitButton('Показать', ['class' => 'sx-button sx-button--secondary sx-button--sm'])
            . Html::endForm();

        $breakdown = '';
        $state = UnitCrm::summary($account);
        $from = $chosen ? $chosen['from'] : $state['termStart'];
        $parts = UnitCrm::breakdown((int)$account['id'], $from, $chosen ? $chosen['to'] : null);
        $sum = max(1, array_sum(array_column($parts['projects'], 'units')));
        foreach (['projects' => 'По проектам', 'people' => 'По людям', 'models' => 'По подключениям и моделям'] as $key => $label) {
            if ($parts[$key]) {
                $breakdown .= Html::tag('p', Html::tag('strong', Html::encode($label) . ': ') . Html::encode(self::top($parts[$key], $sum, 10)));
            }
        }
        $breakdown = Html::tag('p', Html::encode('Остаток ' . UnitCrm::units($state['balance']) . ' юнитов, срок ' . UnitCrm::termText($state['termEnd'])
                . '. Расход ' . ($chosen ? 'выбранного' : 'текущего') . ' срока — ' . UnitCrm::units(array_sum(array_column($parts['projects'], 'units'))) . ' юнитов.'))
            . ($breakdown ?: Html::tag('p', 'Расхода в этом сроке нет.', ['class' => 'text-muted']));

        $head = '';
        foreach (['Когда', 'Запись', 'Юнитов', 'Остаток', 'Проект и человек', 'Подключение и модель', 'Из чего посчитано', 'Комментарий', ''] as $title) {
            $head .= Html::tag('th', Html::encode($title));
        }
        $body = '';
        foreach ($entries as $entry) {
            $amount = (int)$entry['amount'];
            $who = array_filter([
                $entry['site_id'] !== null ? ($sites[(int)$entry['site_id']] ?? 'проект №' . $entry['site_id']) : null,
                $entry['user_id'] !== null ? ($names[(int)$entry['user_id']] ?? '№' . $entry['user_id'])
                    : ($entry['created_by'] !== null ? ($names[(int)$entry['created_by']] ?? '№' . $entry['created_by']) : null),
            ]);
            $basis = '';
            if ($entry['kind'] === 'debit') {
                $basis = $entry['basis'] === 'time' ? 'оценка по времени (движок не сообщил расход)'
                    : 'вход ' . number_format((int)$entry['tokens_input'], 0, ',', ' ') . ', кеш ' . number_format((int)$entry['tokens_cached'], 0, ',', ' ')
                        . ', выход ' . number_format((int)$entry['tokens_output'], 0, ',', ' ')
                        . ((int)$entry['images'] ? ', картинок ' . (int)$entry['images'] : '')
                        . ($entry['rate_input'] !== null ? '; веса ' . (float)$entry['rate_input'] . ' / ' . (float)$entry['rate_cached'] . ' / ' . (float)$entry['rate_output']
                            . ($entry['rate_factor'] !== null && (float)$entry['rate_factor'] !== 1.0 ? ' × ' . (float)$entry['rate_factor'] : '') : '');
            } elseif ($entry['kind'] === 'grant') {
                $basis = trim(($entry['tariff'] ? 'тариф ' . (UnitCrm::tariffs()[$entry['tariff']]['name'] ?? $entry['tariff']) . '; ' : '')
                    . ($entry['term_end'] ? 'до ' . UnitAccount::format('d.m.Y', (int)$entry['term_end']) : '') . ($entry['bill_id'] ? '; счёт №' . $entry['bill_id'] : ''), '; ');
            } elseif ($entry['bill_id']) {
                $basis = 'счёт №' . $entry['bill_id'];
            }
            $refund = $entry['kind'] === 'debit' && $entry['run_id'] !== null
                ? Html::a('Вернуть', '#', ['onclick' => self::open($deal, UnitForm::REFUND, ['run' => (int)$entry['run_id']]), 'data-pjax' => '0']) : '';
            $body .= Html::tag('tr',
                Html::tag('td', UnitAccount::format('d.m.Y H:i', (int)$entry['created_at']), ['style' => 'white-space:nowrap'])
                . Html::tag('td', Html::encode((UnitCrm::KIND_NAMES[$entry['kind']] ?? $entry['kind']) . ($entry['run_id'] !== null ? ' · поручение №' . $entry['run_id'] : '')))
                . Html::tag('td', Html::encode(($amount > 0 ? '+' : '') . number_format($amount, 0, ',', ' ')), ['style' => 'white-space:nowrap;text-align:right'])
                . Html::tag('td', Html::encode(number_format((int)$entry['balance_after'], 0, ',', ' ')), ['style' => 'white-space:nowrap;text-align:right'])
                . Html::tag('td', Html::encode(implode(' · ', $who)))
                . Html::tag('td', Html::encode(trim((string)$entry['engine'] . ($entry['model'] ? ' · ' . $entry['model'] : ''))))
                . Html::tag('td', Html::encode($basis))
                . Html::tag('td', Html::encode((string)$entry['comment']))
                . Html::tag('td', $refund));
        }
        if (!$entries) {
            $body = Html::tag('tr', Html::tag('td', 'Записей нет', ['colspan' => 9, 'class' => 'text-muted']));
        }
        $pages = '';
        $last = max(1, (int)ceil($total / self::PAGE));
        if ($last > 1) {
            $links = [];
            for ($i = 1; $i <= $last; $i++) {
                $links[] = $i === $page ? Html::tag('strong', (string)$i)
                    : Html::a((string)$i, \yii\helpers\Url::current(['page' => $i]), ['data-pjax' => '0']);
            }
            $pages = Html::tag('p', 'Страницы: ' . implode(' ', $links));
        }
        $table = Html::tag('div', Html::tag('table', Html::tag('thead', Html::tag('tr', $head)) . Html::tag('tbody', $body),
            ['class' => 'table table-sm table-hover']), ['style' => 'overflow-x:auto']);

        $content = BackendSurfaceWidget::widget(['title' => 'Юниты SkeekS AI', 'titleTag' => 'h2', 'raised' => true, 'responsive' => true,
                'content' => $breakdown])
            . BackendSurfaceWidget::widget(['title' => 'Журнал (' . $total . ')', 'titleTag' => 'h2', 'raised' => true, 'responsive' => true,
                'content' => $filters . $table . $pages]);
        return $action->controller->renderContent(Html::tag('div', $content, ['class' => 'sx-surface-stack']));
    }

    /** Backend parameters of the current page (pk, layout flags) kept by the filter form. */
    private static function hiddenParams(): string
    {
        $html = '';
        foreach (Yii::$app->request->get() as $name => $value) {
            if (in_array($name, ['kind', 'site', 'user', 'term', 'page'], true)) {
                continue;
            }
            if (is_array($value)) {
                foreach (\yii\helpers\ArrayHelper::flatten([$name => $value]) as $flatName => $flatValue) {
                    $html .= Html::hiddenInput($flatName, $flatValue);
                }
                continue;
            }
            $html .= Html::hiddenInput((string)$name, (string)$value);
        }
        return $html;
    }

    /** @var array|null deal id => account row of the page of the services list */
    private static ?array $listAccounts = null;

    /** The column «SkeekS AI» of the services list: the balance and the term with the tones of the list. */
    public static function column(CmsDeal $deal, $key = null, $index = null, $column = null): string
    {
        if (self::$listAccounts === null || !array_key_exists((int)$deal->id, self::$listAccounts)) {
            $ids = [(int)$deal->id];
            if ($column && $column->grid && $column->grid->dataProvider) {
                $ids = array_merge($ids, array_map(static fn($model) => (int)$model->id, $column->grid->dataProvider->getModels()));
            }
            self::$listAccounts = (self::$listAccounts ?? []) + array_fill_keys($ids, null);
            if (UnitCrm::ready()) {
                foreach ((new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $ids])->all() as $row) {
                    self::$listAccounts[(int)$row['cms_deal_id']] = $row;
                }
            }
        }
        $account = self::$listAccounts[(int)$deal->id];
        if (!$account) {
            return '';
        }
        $balance = (int)$account['balance'];
        $end = $deal->end_at ? (int)$deal->end_at : null;
        $now = time();
        $expired = $end !== null && $end <= $now;
        $tone = $balance < 0 || $expired ? 'danger' : (UnitCrm::isLow($balance, (int)$account['granted']) || UnitCrm::isExpiring($end, $now) ? 'warning' : '');
        $text = $balance < 0 ? 'Долг ' . UnitCrm::units(-$balance) : UnitCrm::units($balance) . ' юнитов';
        return Html::tag('div',
            Html::tag('span', Html::encode($text), ['class' => trim('sx-status ' . ($tone ? 'sx-status--' . $tone : ''))])
            . Html::tag('span', Html::encode(UnitCrm::termText($end, $now)), ['class' => 'sx-collection-cell__secondary']),
            ['class' => 'sx-collection-cell sx-collection-cell--stack']);
    }
}
