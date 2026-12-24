<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\controllers;

use skeeks\cms\ai\service\ClientInvites;
use skeeks\cms\ai\service\models\AiClientInvite;
use skeeks\cms\ai\service\models\AiClientInviteQuery;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitCrmActions;
use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\backend\widgets\BackendEntityLink;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsUser;
use skeeks\cms\queryfilters\QueryFiltersEvent;
use skeeks\cms\widgets\AjaxSelectModel;
use skeeks\cms\widgets\formInputs\datetime\DateTimeInputWidget;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\TextareaField;
use skeeks\yii2\form\fields\WidgetField;
use yii\base\Event;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\helpers\UnsetArrayValue;
use yii\web\NotFoundHttpException;

/**
 * «Пробный доступ SkeekS AI» of the group «Услуги» (step К1-5): people let into SkeekS AI while it is closed to the rest. A right of its own
 * (ClientInvites::PERMISSION); without clients in the project's params the section answers 404. What may be saved — AiClientInvite.
 *
 * `create?lead=` — the same window for the person of a request that has become a deal: he comes from the record of the deal's source,
 * the form shows him and does not let another one be chosen.
 */
class AdminAiClientInviteController extends BackendModelStandartController
{
    /** @var array user id => ClientInvites::facts() */
    private array $facts = [];
    private array $names = [];

    public function init()
    {
        $this->name = 'Пробный доступ SkeekS AI';
        $this->modelShowAttribute = 'asText';
        $this->modelClassName = AiClientInvite::class;
        $this->permissionName = ClientInvites::PERMISSION;
        $this->generateAccessActions = false;
        parent::init();
    }

    public function beforeAction($action)
    {
        if (!ClientInvites::exists()) {
            throw new NotFoundHttpException('Страница не найдена.');
        }
        return parent::beforeAction($action);
    }

    public function actions()
    {
        $current = fn(): bool => $this->model instanceof AiClientInvite && $this->model->current !== null;
        return ArrayHelper::merge(parent::actions(), [
            'index' => [
                'name' => 'Список',
                'emptyState' => ['title' => 'Пока никто не впущен', 'icon' => 'fas fa-user-plus',
                    'description' => 'Добавьте человека, и он сможет войти в SkeekS AI. Люди компаний, у которых есть услуга SkeekS AI, входят сами: их добавлять не нужно.'],
                'noResultsState' => ['title' => 'Ничего не найдено', 'description' => 'Измените условия фильтра или очистите поиск.'],
                'filters' => $this->listFilters(),
                'grid' => $this->listGrid(),
            ],
            'create' => [
                'name' => 'Впустить человека',
                'size' => 'small',
                'buttons' => ['save'],
                'successMessage' => 'Человек впущен в SkeekS AI',
                'fields' => fn($action) => $this->formFields($action->model, self::leadPerson()),
                // The person of the deal is set after the form is loaded as well: a number sent in its place means nothing.
                'on initFormModels' => static fn(Event $e) => self::fromLead($e->sender->model),
                'on beforeValidate' => static fn(Event $e) => self::fromLead($e->sender->model),
            ],
            'update' => [
                'name' => 'Срок и заметка',
                'size' => 'small',
                'buttons' => ['save'],
                'accessCallback' => $current,
                'fields' => fn($action) => $this->formFields($this->model, $this->model->user),
            ],
            'delete' => [
                'name' => 'Убрать доступ',
                'icon' => 'fas fa-user-slash',
                'accessCallback' => $current,
                'confirm' => 'Убрать доступ к SkeekS AI? Новые поручения закроются сразу. Чаты и файлы сохранятся, поручение, которое уже выполняется, закончится.',
            ],
            'delete-multi' => new UnsetArrayValue(),
        ]);
    }

    /** The person of the deal in the address, null — no deal there; a deal the employee does not see or not from SkeekS AI — 404. */
    private static function leadPerson(): ?CmsUser
    {
        $id = \Yii::$app->request->get('lead');
        if ($id === null) {
            return null;
        }
        $lead = is_string($id) && preg_match('/^[1-9][0-9]{0,9}$/D', $id) ? CmsLead::find()->forManager()->andWhere([CmsLead::tableName() . '.id' => (int)$id])->one() : null;
        $person = $lead ? ClientInvites::personOf($lead) : null;
        if (!$person) {
            throw new NotFoundHttpException('Заявка SkeekS AI не найдена.');
        }
        return $person;
    }

    private static function fromLead(AiClientInvite $model): void
    {
        if ($person = self::leadPerson()) {
            $model->user_id = (int)$person->id;
        }
    }

    private function formFields(AiClientInvite $model, ?CmsUser $person): array
    {
        $note = static fn(string $text): array => ['class' => HtmlBlock::class, 'content' => Html::tag('div', Html::tag('p', Html::encode($text)), ['class' => 'col-12'])];
        if ($person) {
            $facts = ClientInvites::facts([(int)$person->id])[(int)$person->id];
            [$state] = ClientInvites::state((int)$person->id);
            $fields = ['person' => ['class' => HtmlBlock::class, 'content' => Html::tag('div', Html::tag('p', Html::tag('strong', Html::encode((string)$person->shortDisplayName))
                    . Html::tag('br') . Html::encode($state)) . Html::error($model, 'user_id', ['class' => 'help-block text-danger']), ['class' => 'col-12'])]];
            if (!$facts['phone'] && $facts['balance'] === null) {
                $fields['phone'] = $note('Телефон не подтверждён: бесплатные юниты человек получит только после подтверждения в профиле SkeekS.');
            }
        } else {
            $fields = ['user_id' => ['class' => WidgetField::class, 'widgetClass' => AjaxSelectModel::class, 'widgetConfig' => [
                'modelClass' => CmsUser::class,
                'searchQuery' => static function ($word = '') {
                    $query = CmsUser::find()->forManager()->andWhere([CmsUser::tableName() . '.is_active' => 1]);
                    if ($word) {
                        $query->search($word);
                    }
                    return $query;
                },
            ]]];
        }
        return $fields + [
            'until_at' => ['class' => WidgetField::class, 'widgetClass' => DateTimeInputWidget::class, 'hint' => 'Последний день доступа. Пусто — без срока.',
                'widgetConfig' => ['type' => DateTimeInputWidget::TYPE_DATE, 'min' => 'today', 'placeholder' => 'Без срока']],
            'note' => ['class' => TextareaField::class, 'hint' => 'Видна только сотрудникам.'],
        ];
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
                    'q' => ['label' => 'Поиск', 'elementOptions' => ['placeholder' => 'Имя, телефон или заметка']],
                    'state' => [
                        'class' => SelectField::class, 'label' => 'Состояние', 'items' => AiClientInviteQuery::states(),
                        // Without a choice — everybody who has not been taken off the list.
                        'on apply' => static fn(QueryFiltersEvent $e) => $e->dataProvider->query->state((string)$e->field->value),
                    ],
                ],
            ],
        ];
    }

    private function listGrid(): array
    {
        $muted = static fn(string $text): string => Html::tag('span', Html::encode($text), ['class' => 'sx-collection-cell__secondary']);
        $stack = static fn(string ...$html): string => Html::tag('div', implode('', $html), ['class' => 'sx-collection-cell sx-collection-cell--stack']);
        $day = static fn(int $time): string => UnitAccount::format('d.m.Y', $time);
        return [
            'on init' => static fn(Event $e) => $e->sender->dataProvider->query->with(['user']),
            'defaultPageSize' => 50,
            'defaultOrder' => ['id' => SORT_DESC],
            'rowOptions' => static fn(AiClientInvite $row): array => $row->current === null || $row->isOver() ? ['class' => 'sx-collection-item--disabled'] : [],
            'visibleColumns' => ['actions', 'user_id', 'until_at', 'using', 'note', 'created_by'],
            'columns' => [
                'user_id' => ['label' => 'Человек', 'format' => 'raw', 'value' => function (AiClientInvite $row, $key = null, $index = null, $column = null) use ($stack) {
                    $facts = $this->facts($row, $column);
                    return $stack(BackendEntityLink::widget(['controllerId' => '/cms/admin-user', 'modelId' => (int)$row->user_id, 'label' => $row->asText(), 'options' => ['class' => 'sx-collection-cell__primary']]),
                        $facts['phone'] ? Html::tag('span', 'Телефон подтверждён', ['class' => 'sx-collection-cell__secondary'])
                            : Html::tag('span', 'Телефон не подтверждён', ['class' => 'sx-status sx-status--warning', 'title' => 'Без подтверждённого телефона бесплатные юниты не начисляются']));
                }],
                'until_at' => ['label' => 'Срок', 'attribute' => 'until_at', 'format' => 'raw', 'value' => static function (AiClientInvite $row) use ($muted, $stack, $day) {
                    if ($row->current === null) {
                        return $stack(Html::tag('span', 'Убран', ['class' => 'sx-status']), $muted($row->removed_at ? $day((int)$row->removed_at) : ''));
                    }
                    if ($row->until_at === null) {
                        return Html::encode('Без срока');
                    }
                    return $row->isOver() ? $stack(Html::tag('span', 'Закончился', ['class' => 'sx-status']), $muted($day((int)$row->until_at))) : Html::encode('до ' . $day((int)$row->until_at));
                }],
                'using' => ['label' => 'Как пользуется', 'format' => 'raw', 'value' => function (AiClientInvite $row, $key = null, $index = null, $column = null) use ($muted, $stack, $day) {
                    $facts = $this->facts($row, $column);
                    $used = $facts['used'] === null ? $muted('Ещё не начинал') : $muted('Последнее поручение ' . $day($facts['used']));
                    if ($facts['company'] !== null) {
                        return $stack(Html::tag('span', Html::encode('За счёт компании ' . $facts['company'])), $used);
                    }
                    return $facts['balance'] === null ? $used : $stack(UnitCrmActions::balanceStatus($facts['balance'], $facts['balance'] > 0 ? 'success' : 'danger'), $used);
                }],
                'note' => ['label' => 'Заметка', 'format' => 'raw', 'value' => static fn(AiClientInvite $row) => $row->note === '' ? $muted('—') : nl2br(Html::encode($row->note))],
                'created_by' => ['label' => 'Кто добавил', 'format' => 'raw', 'value' => function (AiClientInvite $row, $key = null, $index = null, $column = null) use ($muted, $stack, $day) {
                    $this->facts($row, $column);
                    return $stack(Html::tag('span', Html::encode($this->names[(int)$row->created_by] ?? '—')), $muted($day((int)$row->created_at)),
                        $row->current === null && $row->removed_by ? $muted('Убрал: ' . ($this->names[(int)$row->removed_by] ?? 'сотрудник №' . $row->removed_by)) : '');
                }],
            ],
        ];
    }

    /** Facts of the person: for the whole page of the list at once. */
    private function facts(AiClientInvite $row, $column): array
    {
        if (!isset($this->facts[(int)$row->user_id])) {
            $page = $column && $column->grid && $column->grid->dataProvider ? $column->grid->dataProvider->getModels() : [$row];
            $page[] = $row;
            $this->facts += ClientInvites::facts(ArrayHelper::getColumn($page, 'user_id'));
            $this->names += UnitCrm::userNames(array_filter(array_merge(ArrayHelper::getColumn($page, 'created_by'), ArrayHelper::getColumn($page, 'removed_by'))));
        }
        return $this->facts[(int)$row->user_id];
    }
}
