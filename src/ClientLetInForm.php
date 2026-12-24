<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsUser;
use Yii;
use yii\base\Model;
use yii\base\UserException;

/**
 * «Впустить в SkeekS AI» of a deal a request has become (step К1-5): an ordinary personal service for the person of the request with units
 * and a term, by default those of the gift. No right of its own: the section of services, the deal and the client among those the employee
 * sees, as «Добавить» asks (UnitServiceForm).
 *
 * The person comes from the record of the deal's source (ClientRequests::personOf), never from the form. As the other windows it works
 * when it validates for a submit (`$commit`); what is decided at one moment — Gifts::letIn(), under its lock.
 */
final class ClientLetInForm extends Model
{
    public $form_key;
    public $units;
    public $end_date;

    public ?CmsLead $lead = null;
    public ?CmsUser $person = null;
    public bool $commit = false;
    public ?int $dealId = null;

    public function formName()
    {
        return 'AiLetIn';
    }

    public function init()
    {
        parent::init();
        $gift = Gifts::size();
        $this->form_key ??= UnitAccount::formKey();
        $this->units ??= $gift['units'] ?: Gifts::UNITS;
        $this->end_date ??= UnitAccount::format('Y-m-d', time() + $gift['days'] * 86400);
    }

    /** The form for a deal, null — not a deal of a request, or the employee does not see it or its person. */
    public static function forLead(int $id): ?self
    {
        $lead = CmsLead::find()->forManager()->andWhere([CmsLead::tableName() . '.id' => $id])->one();
        $person = $lead ? self::person($lead) : null;
        return $person && self::sees($person) ? new self(['lead' => $lead, 'person' => $person]) : null;
    }

    public static function person(CmsLead $lead): ?CmsUser
    {
        $user = ClientRequests::personOf((string)$lead->source_type, (string)$lead->source_ref);
        return $user === null ? null : CmsUser::findOne($user);
    }

    public static function sees(CmsUser $person): bool
    {
        return CmsUser::find()->forManager()->andWhere([CmsUser::tableName() . '.id' => (int)$person->id])->exists();
    }

    public function attributeLabels()
    {
        return ['units' => 'Юнитов', 'end_date' => 'Услуга действует до'];
    }

    public function rules()
    {
        return [
            ['form_key', 'match', 'pattern' => '/^form:[0-9a-f]{32}$/D', 'message' => 'Форма устарела: откройте её заново.'],
            ['form_key', 'required', 'message' => 'Форма устарела: откройте её заново.'],
            ['units', 'filter', 'filter' => static fn($value) => is_string($value) ? preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value) : $value],
            ['units', 'required', 'message' => 'Укажите, сколько юнитов начислить.'],
            // On the server only, as in UnitForm: the browser would refuse «500 000» before the spaces are dropped.
            ['units', 'integer', 'message' => 'Целое число юнитов.', 'enableClientValidation' => false],
            ['units', 'integer', 'min' => 1, 'max' => 1000000000000, 'tooSmall' => 'Не меньше одного юнита.', 'tooBig' => 'Не больше триллиона юнитов.', 'enableClientValidation' => false],
            ['end_date', 'required', 'message' => 'Укажите последний день.'],
            ['end_date', 'date', 'format' => 'php:Y-m-d', 'message' => 'Не похоже на дату.'],
            ['end_date', function ($attribute) {
                $day = UnitAccount::parseDay((string)$this->$attribute);
                if ($day === null || UnitAccount::endOfDay($day) < time()) {
                    $this->addError($attribute, 'Дата окончания не может быть в прошлом.');
                }
            }],
        ];
    }

    public function afterValidate()
    {
        parent::afterValidate();
        if (!$this->commit || $this->hasErrors()) {
            return;
        }
        try {
            $this->perform();
        } catch (UserException $e) {
            $this->addError('units', $e->getMessage());
        }
    }

    public function perform(): void
    {
        $end = (int)UnitAccount::parseDay((string)$this->end_date);
        $made = Gifts::letIn((int)$this->person->id, (int)$this->units, $end, (string)$this->form_key, (int)$this->lead->id);
        $this->dealId = $made['deal'];
        if (!$made['repeated'] && ($deal = CmsDeal::findOne($this->dealId))) {
            Yii::$app->get('dealAccess')->writeDealLog($deal, 'Человек впущен в SkeekS AI из сделки №' . (int)$this->lead->id . ': ' . UnitCrm::units((int)$this->units) . ' юнитов до ' . UnitAccount::format('d.m.Y', $end) . '.');
        }
    }
}
