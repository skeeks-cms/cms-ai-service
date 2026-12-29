<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\controllers;

use skeeks\cms\ai\service\ClientCrmActions;
use skeeks\cms\ai\service\EngineLimitsView;
use skeeks\cms\ai\service\Extension;
use skeeks\cms\ai\service\models\AiUnitAccount;
use skeeks\cms\ai\service\models\AiUnitAccountQuery;
use skeeks\cms\ai\service\ServersView;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitCrmActions;
use skeeks\cms\ai\service\UnitForm;
use skeeks\cms\ai\service\UnitServiceForm;
use skeeks\cms\backend\actions\BackendModelAction;
use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\backend\helpers\BackendUrlHelper;
use skeeks\cms\backend\ViewBackendAction;
use skeeks\cms\crm\WorkerVisibilityFilter;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsUser;
use skeeks\cms\queryfilters\QueryFiltersEvent;
use skeeks\cms\widgets\AjaxSelectModel;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\WidgetField;
use yii\base\Event;
use yii\db\Expression;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\UnsetArrayValue;
use yii\web\JsExpression;
use yii\web\NotFoundHttpException;

/**
 * The section «SkeekS AI» of the group «Услуги»: unit accounts of the services the employee sees, with the tones and the
 * order of the other service lists («Сайты», «Продвижение»), and the journal of units as its tab.
 *
 * No rights of its own: the permission of the services section, and of the records — the services the employee sees
 * (AiUnitAccountQuery::forManager; the windows check UnitCrm::canManage again). The windows «Начислить», «Докупить»,
 * «Корректировка» are those of the service card (UnitCrmActions::rowActions).
 */
class AdminAiUnitAccountController extends BackendModelStandartController
{
    // A record opens only with a service the employee sees, otherwise 404.
    use \skeeks\cms\controllers\traits\ManagerScopedModel;

    private ?array $siteNames = null;
    /** @var array account id => facts of the page (UnitCrm::listFacts) */
    private array $facts = [];
    private array $userNames = [];

    public function init()
    {
        $this->name = 'SkeekS AI';
        $this->modelShowAttribute = 'asText';
        $this->modelClassName = AiUnitAccount::class;
        $this->modelDefaultAction = 'service';
        $this->permissionName = UnitCrm::SERVICES_PERMISSION;
        $this->generateAccessActions = false;
        parent::init();
    }

    public function beforeAction($action)
    {
        if (!UnitCrm::configured() || !UnitCrm::ready()) {
            throw new NotFoundHttpException('Страница не найдена.');
        }
        return parent::beforeAction($action);
    }

    public function actions()
    {
        $actions = ArrayHelper::merge(parent::actions(), [
            // An account belongs to its service for good and changes only by entries of its journal.
            'update' => new UnsetArrayValue(),
            'delete' => new UnsetArrayValue(),
            'delete-multi' => new UnsetArrayValue(),
            'service' => [
                'class' => BackendModelAction::class,
                'name' => 'Карточка услуги',
                'icon' => 'fas fa-file-signature',
                'priority' => 10,
                'accessCallback' => static fn($action) => UnitCrmActions::allowed($action, true),
                'callback' => fn() => $this->redirect((string)BackendUrlHelper::createByParams([UnitCrm::DEAL_ROUTE . '/view', 'pk' => (int)$this->model->cms_deal_id])
                    ->setBackendParamsByCurrentRequest()->url),
            ],
            'create' => [
                'name' => 'Добавить',
                'size' => 'small',
                'buttons' => ['save'],
                'successMessage' => 'Услуга создана, счёт юнитов подключён',
                'fields' => [$this, 'createFields'],
                // The window goes on to «Начислить» of the new account instead of closing.
                'activeFormConfig' => ['clientCallback' => self::nextStepCallback()],
                'on initFormModels' => static function (Event $event) {
                    $event->sender->formModels = ['service' => new UnitServiceForm()];
                },
                // Only a submit validates: the validation of the form creates the service (UnitServiceForm::afterValidate).
                'on beforeValidate' => static function (Event $event) {
                    $event->sender->formModels['service']->commit = true;
                },
                'on beforeSave' => static function (Event $event) {
                    $event->sender->isSaveFormModels = false;
                    $event->sender->afterSaveUrl = (string)BackendUrlHelper::createByParams(['/cmsAiService/admin-ai-unit-account/' . UnitForm::GRANT,
                        'pk' => (int)$event->sender->formModels['service']->accountId])->enableEmptyLayout()->enableNoActions()->enableNoModelActions()->url;
                },
            ],
            // The window of a deal a request from the site has become (step К1-5).
            'let-in' => ClientCrmActions::letInAction(),
            'journal' => [
                'class' => ViewBackendAction::class,
                'name' => 'Журнал юнитов',
                'icon' => 'fas fa-list',
                'callback' => static fn($action) => AdminAiUnitEntryController::renderTab($action),
            ],
            EngineLimitsView::LIFT => EngineLimitsView::liftAction(),
            EngineLimitsView::REFRESH => EngineLimitsView::refreshAction(),
            'index' => [
                'name' => 'Список',
                // Limits of the connections, for administrators.
                'on beforeRender' => static function (Event $event) {
                    $event->content = ServersView::render() . EngineLimitsView::render() . implode('', array_map(static fn(Extension $e): string => $e->sections(), Extension::all())) . $event->content;
                },
                'emptyState' => [
                    'title' => 'Услуг SkeekS AI пока нет',
                    'description' => 'Добавьте услугу: выберите клиента, затем начислите юниты по тарифу.',
                    'icon' => 'fas fa-coins',
                    // «Добавить» is in the navigation of the section, as in the neighbour sections.
                    'action' => ['label' => ''],
                ],
                'noResultsState' => ['title' => 'Ничего не найдено', 'description' => 'Измените условия фильтра или очистите поиск.'],
                'filters' => $this->listFilters(),
                'grid' => $this->listGrid(),
            ],
        ], UnitCrmActions::rowActions(), Extension::merged('sectionActions'));
        // «Доступны сотруднику»: the records the chosen employee sees (administrator only).
        return class_exists(WorkerVisibilityFilter::class) ? WorkerVisibilityFilter::applyToActions($actions) : $actions;
    }

    private function listFilters(): array
    {
        return [
            'autoFilters' => false,
            'visibleFilters' => ['q', 'state'],
            'filtersModel' => [
                'rules' => [[['q', 'state'], 'safe']],
                'attributeDefines' => ['q', 'state'],
                'attributeLabels' => ['q' => 'Поиск', 'state' => 'Состояние'],
                'fields' => [
                    'q' => ['label' => 'Поиск', 'elementOptions' => ['placeholder' => 'Услуга или клиент']],
                    'state' => [
                        'class' => SelectField::class, 'label' => 'Состояние', 'items' => AiUnitAccountQuery::states(),
                        'on apply' => static function (QueryFiltersEvent $e) {
                            if ((string)$e->field->value !== '') {
                                $e->dataProvider->query->state((string)$e->field->value);
                            }
                        },
                    ],
                ],
            ],
        ];
    }

    private function listGrid(): array
    {
        $muted = static fn(string $text): string => Html::tag('span', Html::encode($text), ['class' => 'sx-collection-cell__secondary']);
        $stack = static fn(string $html): string => Html::tag('div', $html, ['class' => 'sx-collection-cell sx-collection-cell--stack']);
        $table = AiUnitAccount::tableName();

        return [
            'on init' => static function (Event $e) use ($table) {
                /** @var AiUnitAccountQuery $query */
                $query = $e->sender->dataProvider->query;
                $query->forManager()->joinWith('deal as deal')->with(['deal.company.cmsImage', 'deal.user.image']);
                $query->select([
                    $table . '.*',
                    // The order only: tones of UnitCrm::tone; an endless term after those with a date.
                    'tone_order' => $query->toneOrder(),
                    'term_order' => new Expression('IF(deal.end_at > 0, deal.end_at, 4102444800)'),
                ]);
            },
            'defaultPageSize' => 50,
            'sortAttributes' => [
                'tone_order' => ['asc' => ['tone_order' => SORT_ASC], 'desc' => ['tone_order' => SORT_DESC], 'name' => 'Требует внимания'],
                'term_order' => ['asc' => ['term_order' => SORT_ASC], 'desc' => ['term_order' => SORT_DESC], 'name' => 'Срок'],
            ],
            'defaultOrder' => ['tone_order' => SORT_ASC, 'term_order' => SORT_ASC],
            // As in «Сайты»: over or in debt — red and first, ending or low — yellow, a service switched off — pale.
            'rowOptions' => static function (AiUnitAccount $account) {
                if (!$account->deal || !$account->deal->is_active) {
                    return ['class' => 'sx-collection-item--disabled'];
                }
                $tone = $account->getTone();
                return $tone !== '' ? ['class' => 'sx-collection-item--' . $tone] : [];
            },
            'visibleColumns' => ['actions', 'deal', 'balance', 'term', 'tariff', 'spent', 'projects', 'last_run'],
            'columns' => [
                'deal' => ['label' => 'Услуга и клиент', 'format' => 'raw',
                    'value' => static fn(AiUnitAccount $account) => $account->deal ? UnitCrmActions::dealCell($account->deal, true) : ''],
                'tariff' => ['label' => 'Тариф', 'format' => 'raw',
                    'value' => static fn(AiUnitAccount $account) => $account->getTariffName() !== null ? Html::encode($account->getTariffName())
                        : $muted((int)$account->granted > 0 ? 'Свой объём' : '—')],
                'balance' => ['label' => 'Остаток', 'attribute' => 'balance', 'format' => 'raw',
                    'value' => static fn(AiUnitAccount $account) => (int)$account->balance === 0 && $account->term_started_at === null
                        ? Html::tag('span', 'Не начислены', ['class' => 'sx-status'])
                        : UnitCrmActions::balanceStatus((int)$account->balance, (int)$account->balance < 0 ? 'danger'
                            : (UnitCrm::isLow((int)$account->balance, (int)$account->granted) ? 'warning' : 'success'))],
                'term' => ['label' => 'Срок', 'attribute' => 'term_order', 'format' => 'raw',
                    'value' => static function (AiUnitAccount $account) use ($muted) {
                        $end = $account->getTermEnd();
                        if ($end === null) {
                            return $muted('Не начат');
                        }
                        $now = time();
                        $tone = $end <= $now ? ' sx-text--danger' : (UnitCrm::isExpiring($end, $now) ? ' sx-text--warning' : '');
                        return Html::tag('time', Html::tag('strong', Html::encode(UnitAccount::format('d.m.Y', $end)))
                            . Html::tag('small', Html::encode(\Yii::$app->formatter->asRelativeTime($end))), ['class' => 'sx-collection-cell__date' . $tone]);
                    }],
                'spent' => ['label' => 'Израсходовано в сроке', 'format' => 'raw',
                    'value' => function (AiUnitAccount $account, $key = null, $index = null, $column = null) use ($muted, $stack) {
                        $spent = $this->facts($account, $column)['spent'];
                        $granted = (int)$account->granted;
                        if ($granted <= 0 && !$spent) {
                            return $muted('—');
                        }
                        return $stack(Html::tag('span', Html::encode(UnitCrm::units($spent)))
                            . $muted($granted > 0 ? 'из ' . UnitCrm::units($granted) . ' (' . (int)round($spent * 100 / $granted) . ' %)' : 'без начисления'));
                    }],
                'projects' => ['label' => 'Проекты', 'format' => 'raw',
                    'value' => function (AiUnitAccount $account, $key = null, $index = null, $column = null) use ($muted) {
                        $names = array_map(fn(int $site) => $this->siteNames()[$site] ?? 'Проект №' . $site, $this->facts($account, $column)['sites']);
                        return $names ? Html::encode(implode(', ', $names)) : $muted('Не привязаны');
                    }],
                'last_run' => ['label' => 'Последнее поручение', 'format' => 'raw',
                    'value' => function (AiUnitAccount $account, $key = null, $index = null, $column = null) use ($muted, $stack) {
                        $run = $this->facts($account, $column)['run'];
                        if (!$run) {
                            return $muted('Не было');
                        }
                        return $stack(Html::tag('span', Html::encode(UnitAccount::format('d.m.Y H:i', (int)$run['created_at'])))
                            . $muted($this->userNames[(int)$run['created_by']] ?? ''));
                    }],
            ],
        ];
    }

    /** Facts of the account: for the whole page of the list at once. */
    private function facts(AiUnitAccount $account, $column): array
    {
        if (!isset($this->facts[(int)$account->id])) {
            $page = $column && $column->grid && $column->grid->dataProvider ? $column->grid->dataProvider->getModels() : [$account];
            $this->facts = UnitCrm::listFacts(array_merge([(int)$account->id], ArrayHelper::getColumn($page, 'id'))) + $this->facts;
            $this->userNames += UnitCrm::userNames(array_filter(array_map(static fn(array $facts) => (int)($facts['run']['created_by'] ?? 0), $this->facts)));
        }
        return $this->facts[(int)$account->id];
    }

    private function siteNames(): array
    {
        return $this->siteNames ??= UnitCrm::siteNames();
    }

    /** «Добавить»: the client — a company or a person — and the name of the service. */
    public function createFields($action): array
    {
        /** @var UnitServiceForm $form */
        $form = $action->formModels['service'];
        $id = static fn(string $attribute): string => Html::getInputId($form, $attribute);
        $client = static fn(string $class): array => ['class' => WidgetField::class, 'widgetClass' => AjaxSelectModel::class, 'widgetConfig' => [
            'modelClass' => $class,
            'searchQuery' => static function ($word = '') use ($class) {
                $query = $class::find()->forManager();
                if ($word) {
                    $query->search($word);
                }
                return $query;
            },
        ]];
        $this->registerClientChoice($id('cms_company_id'), $id('cms_user_id'), (bool)$form->cms_user_id);
        return [
            ['class' => HtmlBlock::class, 'content' => Html::activeHiddenInput($form, 'form_key')
                . Html::tag('div', Html::tag('p', 'Будет создана услуга «SkeekS AI» с пустым счётом юнитов. Следующим шагом можно сразу начислить юниты.'), ['class' => 'col-12'])
                . Html::tag('div', Html::tag('div',
                    Html::button('Компания', ['class' => 'btn btn-default', 'data-sx-ai-client' => $id('cms_company_id'), 'aria-pressed' => 'false'])
                    . Html::button('Частное лицо', ['class' => 'btn btn-default', 'data-sx-ai-client' => $id('cms_user_id'), 'aria-pressed' => 'false']),
                    ['class' => 'btn-group btn-block', 'role' => 'group', 'aria-label' => 'Кто клиент']), ['class' => 'col-12 form-group'])],
            'service.cms_company_id' => $client(CmsCompany::class),
            'service.cms_user_id' => $client(CmsUser::class),
            'service.name',
        ];
    }

    /** One of the two fields of the client is shown; the other is emptied when the kind of the client is changed. */
    private function registerClientChoice(string $company, string $person, bool $isPerson): void
    {
        $ids = Json::htmlEncode([$company, $person]);
        $current = Json::htmlEncode($isPerson ? $person : $company);
        $this->view->registerJs(<<<JS
(function (ids, current) {
    var choose = function (id, clear) {
        ids.forEach(function (one) {
            $('.field-' + one).toggle(one === id);
            if (clear && one !== id) { $('#' + one).val('').trigger('change'); }
        });
        $('[data-sx-ai-client]').each(function () {
            var on = $(this).data('sx-ai-client') === id;
            $(this).toggleClass('btn-primary', on).toggleClass('btn-default', !on).attr('aria-pressed', on ? 'true' : 'false');
        });
    };
    $(document).off('click.sxAiClient').on('click.sxAiClient', '[data-sx-ai-client]', function () {
        choose($(this).data('sx-ai-client'), true);
    });
    choose(current, false);
})({$ids}, {$current});
JS
        );
    }

    /**
     * After a create the standard window closes; this one refreshes the list that opened it and goes on to `afterSaveUrl`
     * («Начислить юниты» of the new account). Errors are shown as the standard form shows them.
     */
    private static function nextStepCallback(): JsExpression
    {
        return new JsExpression(<<<'JS'
function (form) {
    form.on('success', function (e, response) {
        $('.sx-buttons-standart .sx-success-meessage', form.jForm).empty().append($('<span>').text(response.message));
        form.jForm.removeClass('sx-form-data-changed');
        sx.Window.openerWidgetTriggerEvent('model-create', {'submitBtn': 'apply'});
        window.location.href = response.data.afterSaveUrl;
    });
    form.on('error', function (e, response) {
        response = response || {};
        var messages = [];
        $.each((response.data && response.data.validation) || {}, function (attribute, errors) {
            $.each(Array.isArray(errors) ? errors : [errors], function (i, error) {
                if (typeof error === 'string' && error.trim() && messages.indexOf(error.trim()) === -1) { messages.push(error.trim()); }
            });
        });
        var message = messages.join(' ') || response.message || 'Попробуйте ещё раз.';
        $('.sx-buttons-standart .sx-success-meessage', form.jForm).empty()
            .append($('<span>', {'class': 'sx-form-submit-error', 'role': 'alert'}).text('Не удалось сохранить. ' + message));
    });
}
JS
        );
    }
}
