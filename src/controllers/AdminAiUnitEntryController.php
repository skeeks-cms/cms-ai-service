<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\controllers;

use skeeks\cms\ai\service\models\AiUnitEntry;
use skeeks\cms\ai\service\models\AiUnitEntryQuery;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitCrmActions;
use skeeks\cms\ai\service\UnitForm;
use skeeks\cms\backend\BackendAction;
use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\crm\WorkerVisibilityFilter;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsUser;
use skeeks\cms\queryfilters\QueryFiltersEvent;
use skeeks\cms\widgets\AjaxSelectModel;
use skeeks\cms\widgets\formInputs\daterange\DaterangeInputWidget;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\WidgetField;
use yii\base\Event;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\helpers\UnsetArrayValue;
use yii\web\NotFoundHttpException;

/**
 * The journal of units: one standard list in two places — the tab «Журнал» of the section «SkeekS AI» (every service the
 * employee sees) and the tab «SkeekS AI» of a service card ($deal: only this service, without the columns and filters
 * that would repeat it). Only a list: entries are written by UnitAccount, a refund is a window of the service.
 */
class AdminAiUnitEntryController extends BackendModelStandartController
{
    /** The service whose journal is shown, null — the journal of all services the employee sees. */
    public ?CmsDeal $deal = null;
    /** A term of the service [from, to (null — running)] the list is limited to (UnitCrm::terms). */
    public ?array $term = null;

    private array $projectNames = [];
    /** @var array user id => name, of the page of the list */
    private array $userNames = [];

    public function init()
    {
        $this->name = 'Журнал юнитов SkeekS AI';
        $this->modelShowAttribute = 'asText';
        $this->modelClassName = AiUnitEntry::class;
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

    /**
     * The list as a tab of another section: its saved views and settings are kept under the tab.
     *
     * @param array  $params  parameters of the tab the filter form keeps
     * @param string $before  HTML above the list
     */
    public static function renderTab(BackendAction $tab, ?CmsDeal $deal = null, ?array $term = null, array $params = [], string $before = ''): string
    {
        /** @var self $controller */
        $controller = \Yii::$app->createController('/cmsAiService/admin-ai-unit-entry')[0];
        $controller->deal = $deal;
        $controller->term = $term;
        // The address of the tab goes into the config: the action builds its filter form in init(), set later it would send the
        // filters of a service to the common journal.
        $controller->actionsMap = ['index' => ['configKey' => $tab->uniqueId, 'backendShowingKey' => $tab->uniqueId,
            'url' => array_merge((array)$tab->urlData, $params)] + ($deal ? ['backendShowings' => false] : [])];
        $index = $controller->actions['index'];
        if ($before !== '') {
            $index->on('beforeRender', static function (Event $event) use ($before) {
                $event->content = $before;
            });
        }
        return (string)$index->run();
    }

    public function actions()
    {
        $one = $this->deal !== null;
        $actions = ArrayHelper::merge(parent::actions(), [
            'create' => new UnsetArrayValue(),
            'update' => new UnsetArrayValue(),
            'delete' => new UnsetArrayValue(),
            'delete-multi' => new UnsetArrayValue(),
            'index' => [
                'name' => 'Журнал',
                'emptyState' => [
                    'title' => 'Записей в журнале пока нет',
                    'description' => 'Здесь видны начисления, докупки, расход поручений, сгорание и корректировки юнитов.',
                    'icon' => 'fas fa-coins',
                    'action' => ['label' => ''],
                ],
                'noResultsState' => ['title' => 'Ничего не найдено', 'description' => 'Измените условия фильтра или очистите поиск.'],
                'hideFiltersOnSmallLists' => false,
                'filters' => $this->journalFilters($one),
                'grid' => $this->journalGrid($one),
            ],
        ]);
        // «Доступны сотруднику»: the records the chosen employee sees (administrator only).
        return $one || !class_exists(WorkerVisibilityFilter::class) ? $actions : WorkerVisibilityFilter::applyToActions($actions);
    }

    /** The entries the list and the choices of its filters are taken from: the rights first, then the service and the term. */
    private function scope(AiUnitEntryQuery $query): AiUnitEntryQuery
    {
        $table = AiUnitEntry::tableName();
        $query->forManager();
        if ($this->deal) {
            $query->deals(['id' => (int)$this->deal->id]);
        }
        if ($this->term) {
            $query->andWhere(['>=', $table . '.created_at', $this->term['from']])->andFilterWhere(['<', $table . '.created_at', $this->term['to']]);
        }
        return $query;
    }

    private function journalFilters(bool $one): array
    {
        $apply = static fn(callable $do): callable => static function (QueryFiltersEvent $e) use ($do) {
            if ($e->field->value !== null && $e->field->value !== '' && $e->field->value !== []) {
                $do($e->dataProvider->query, $e->field->value);
            }
        };
        $choice = static fn(string $label, string $class, callable $query, callable $do): array => [
            'class' => WidgetField::class, 'label' => $label, 'widgetClass' => AjaxSelectModel::class,
            'widgetConfig' => ['modelClass' => $class, 'searchQuery' => static function ($word = '') use ($query) {
                $found = $query();
                if ($word) {
                    $found->search($word);
                }
                return $found;
            }],
            'on apply' => $apply($do),
        ];
        // Only projects and people of the entries the employee sees; asked for when a field is drawn.
        $sites = function (): array {
            $ids = $this->scope(AiUnitEntry::find())->select(AiUnitEntry::tableName() . '.ai_project_id')->andWhere(['not', [AiUnitEntry::tableName() . '.ai_project_id' => null]])->distinct()->column();
            return [AiUnitEntryQuery::NO_SITE => UnitCrm::NO_PROJECT] + array_filter(Projects::labels($ids), 'is_string');
        };
        $people = function (): array {
            $table = AiUnitEntry::tableName();
            return UnitCrm::userNames(array_filter($this->scope(AiUnitEntry::find())->select(["COALESCE($table.user_id, $table.created_by)"])->distinct()->column()));
        };
        $fields = [
            // Inside one service there is no service or client to look for: a run or a word of the comment.
            'q' => $one ? ['label' => 'Поиск', 'elementOptions' => ['placeholder' => 'Номер поручения или комментарий'],
                    'on apply' => $apply(static fn(AiUnitEntryQuery $query, $value) => $query->text((string)$value))]
                : ['label' => 'Поиск', 'elementOptions' => ['placeholder' => 'Услуга или клиент']],
            'deal' => $choice('Услуга', CmsDeal::class,
                static fn() => CmsDeal::find()->forManager()->andWhere([CmsDeal::tableName() . '.id' => (new \yii\db\Query())->from(UnitAccount::ACCOUNT)->select('cms_deal_id')]),
                static fn(AiUnitEntryQuery $query, $value) => $query->deals(['id' => (int)$value])),
            'company' => $choice('Компания', CmsCompany::class, static fn() => CmsCompany::find()->forManager(),
                static fn(AiUnitEntryQuery $query, $value) => $query->deals(['cms_company_id' => (int)$value])),
            'client' => $choice('Клиент', CmsUser::class, static fn() => CmsUser::find()->forManager(),
                static fn(AiUnitEntryQuery $query, $value) => $query->deals(['cms_user_id' => (int)$value])),
            'kind' => ['class' => SelectField::class, 'label' => 'Запись', 'multiple' => true, 'items' => UnitCrm::KIND_NAMES,
                'on apply' => $apply(static fn(AiUnitEntryQuery $query, $value) => $query->andWhere([AiUnitEntry::tableName() . '.kind' => array_map('strval', (array)$value)]))],
            'project' => ['class' => SelectField::class, 'label' => 'Проект', 'items' => $sites,
                'on apply' => $apply(static fn(AiUnitEntryQuery $query, $value) => $query->project((string)$value))],
            'person' => ['class' => SelectField::class, 'label' => 'Человек', 'items' => $people,
                'on apply' => $apply(static fn(AiUnitEntryQuery $query, $value) => $query->person((int)$value))],
            'period' => ['class' => WidgetField::class, 'label' => 'Период', 'widgetClass' => DaterangeInputWidget::class,
                'widgetConfig' => ['options' => ['placeholder' => 'Диапазон дат']],
                'on apply' => $apply(static function (AiUnitEntryQuery $query, $value) {
                    if ($range = self::period((string)$value)) {
                        $query->andWhere(['between', AiUnitEntry::tableName() . '.created_at', $range[0], $range[1]]);
                    }
                })],
        ];
        $names = $one ? ['q', 'kind', 'project', 'person', 'period'] : array_keys($fields);
        $labels = array_map(static fn(array $field): string => $field['label'], $fields);
        return [
            'autoFilters' => false,
            'visibleFilters' => $names,
            'filtersModel' => [
                'rules' => [[$names, 'safe']],
                'attributeDefines' => $names,
                'attributeLabels' => array_intersect_key($labels, array_flip($names)),
                'fields' => array_intersect_key($fields, array_flip($names)),
            ],
        ];
    }

    /** The chosen days as whole days of the CRM (UnitAccount::dayZone): [the first second, the last second], null for not dates. */
    public static function period(string $value): ?array
    {
        $range = DaterangeInputWidget::parseRange($value);
        if (!$range) {
            return null;
        }
        // The widget reads the days in the zone of the application; the days themselves are what was chosen.
        $from = UnitAccount::parseDay(date('Y-m-d', $range[0]));
        $to = UnitAccount::parseDay(date('Y-m-d', $range[1]));
        return $from !== null && $to !== null ? [$from, UnitAccount::endOfDay($to)] : null;
    }

    private function journalGrid(bool $one): array
    {
        $muted = static fn(string $text): string => $text === '' ? '' : Html::tag('span', Html::encode($text), ['class' => 'sx-collection-cell__secondary']);
        $stack = static fn(string $first, string $second = ''): string => Html::tag('div', ($first === '' ? '' : Html::tag('span', $first)) . $second,
            ['class' => 'sx-collection-cell sx-collection-cell--stack']);
        $number = static fn(int $value): string => number_format($value, 0, ',', ' ');
        $right = ['style' => 'text-align:right;white-space:nowrap;'];

        return [
            'on init' => function (Event $e) {
                $this->scope($e->sender->dataProvider->query)->with(['account.deal.company', 'account.deal.user']);
            },
            'defaultPageSize' => 50,
            'defaultOrder' => ['id' => SORT_DESC],
            'visibleColumns' => array_values(array_diff(['created_at', 'kind', 'amount', 'balance_after', 'deal', 'who', 'engine', 'basisText', 'comment', 'refund'],
                $one ? ['deal'] : [])),
            'columns' => [
                'created_at' => ['label' => 'Когда', 'format' => 'raw', 'contentOptions' => ['style' => 'white-space:nowrap;'],
                    'value' => static fn(AiUnitEntry $entry) => Html::encode(UnitAccount::format('d.m.Y H:i', (int)$entry->created_at))],
                'kind' => ['label' => 'Запись', 'format' => 'raw',
                    'value' => static fn(AiUnitEntry $entry) => $stack(Html::encode($entry->getKindName()), $muted($entry->run_id !== null ? 'поручение №' . $entry->run_id : ''))],
                'amount' => ['label' => 'Юнитов', 'format' => 'raw', 'headerOptions' => $right, 'contentOptions' => $right,
                    'value' => static fn(AiUnitEntry $entry) => Html::tag('strong', ((int)$entry->amount > 0 ? '+' : '') . $number((int)$entry->amount))],
                'balance_after' => ['label' => 'Остаток', 'format' => 'raw', 'headerOptions' => $right, 'contentOptions' => $right,
                    'value' => static fn(AiUnitEntry $entry) => $number((int)$entry->balance_after)],
                'deal' => ['label' => 'Услуга', 'format' => 'raw',
                    'value' => static fn(AiUnitEntry $entry) => $entry->account && $entry->account->deal
                        ? UnitCrmActions::dealCell($entry->account->deal) : ''],
                'who' => ['label' => 'Проект и человек', 'format' => 'raw',
                    'value' => function (AiUnitEntry $entry, $key = null, $index = null, $column = null) use ($stack, $muted) {
                        $site = $this->projectName($entry, $column);
                        $person = $this->personName($entry, $column);
                        return $site !== '' ? $stack(Html::encode($site), $muted($person)) : $stack(Html::encode($person));
                    }],
                'engine' => ['label' => 'Подключение и модель', 'format' => 'raw',
                    'value' => static fn(AiUnitEntry $entry) => $stack(Html::encode((string)$entry->engine), $muted((string)$entry->getAttribute('model')))],
                'basisText' => ['label' => 'Из чего посчитано', 'format' => 'raw', 'value' => static fn(AiUnitEntry $entry) => $muted($entry->getBasisText())],
                'comment' => ['label' => 'Комментарий', 'format' => 'raw', 'value' => static fn(AiUnitEntry $entry) => Html::encode((string)$entry->comment)],
                'refund' => ['label' => '', 'format' => 'raw',
                    'value' => fn(AiUnitEntry $entry) => $entry->kind === 'debit' && $entry->run_id !== null && ($deal = $this->deal ?: ($entry->account ? $entry->account->deal : null))
                        ? Html::a('Вернуть', '#', ['title' => 'Вернуть юниты за поручение', 'data-pjax' => '0',
                            'onclick' => UnitCrmActions::open($deal, UnitForm::REFUND, ['run' => (int)$entry->run_id])]) : ''],
            ],
        ];
    }

    /** The project of the run's chat, '' for a chat without one; names of the whole page in one go. */
    private function projectName(AiUnitEntry $entry, $column): string
    {
        $id = (int)$entry->ai_project_id;
        if ($id && !array_key_exists($id, $this->projectNames)) {
            $entries = $column && $column->grid && $column->grid->dataProvider ? $column->grid->dataProvider->getModels() : [$entry];
            $this->projectNames += Projects::labels(array_merge([$id], array_map(static fn(AiUnitEntry $one) => (int)$one->ai_project_id, $entries)));
        }
        return (string)($this->projectNames[$id] ?? '');
    }

    /** The person of the run, else who made the entry; names of the whole page in one query. */
    private function personName(AiUnitEntry $entry, $column): string
    {
        $id = (int)($entry->user_id ?? $entry->created_by);
        if (!$id) {
            return '';
        }
        if (!isset($this->userNames[$id])) {
            $entries = $column && $column->grid && $column->grid->dataProvider ? $column->grid->dataProvider->getModels() : [$entry];
            $ids = array_filter(array_map(static fn(AiUnitEntry $one) => (int)($one->user_id ?? $one->created_by), $entries));
            $this->userNames = UnitCrm::userNames($ids) + array_combine($ids, array_map(static fn(int $one) => 'Сотрудник №' . $one, $ids)) + $this->userNames;
        }
        return $this->userNames[$id] ?? 'Сотрудник №' . $id;
    }
}
