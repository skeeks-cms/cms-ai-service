<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsDealType;
use skeeks\cms\models\CmsUser;
use Yii;
use yii\base\Model;
use yii\base\UserException;

/**
 * «Добавить» of the section «SkeekS AI»: a service of the type «SkeekS AI» for a client with its empty unit account, in
 * one transaction — neither a service without an account nor an account without a service is left.
 *
 * As the windows of UnitForm it works when it validates for a submit (`$commit`). The key issued when the form opened is
 * kept by the account (cms_ai_account.open_key, unique): the same form sent twice, also at the same moment, gives the
 * service created the first time.
 */
final class UnitServiceForm extends Model
{
    public $form_key;
    public $cms_company_id;
    public $cms_user_id;
    public $name;

    /** Set by the window action for a submit: validation then does the operation. */
    public bool $commit = false;
    /** The service created (or found by the key). */
    public ?CmsDeal $deal = null;
    /** The account of the service. */
    public ?int $accountId = null;
    /** The service had been created by this form before. */
    public bool $repeated = false;

    public function formName()
    {
        return 'AiUnitService';
    }

    public function init()
    {
        parent::init();
        $this->form_key ??= UnitAccount::formKey();
        $this->name ??= UnitCrm::DEAL_TYPE;
    }

    public function attributeLabels()
    {
        return ['cms_company_id' => 'Компания', 'cms_user_id' => 'Клиент', 'name' => 'Название услуги'];
    }

    public function rules()
    {
        return [
            ['form_key', 'match', 'pattern' => '/^form:[0-9a-f]{32}$/D', 'message' => 'Форма устарела: откройте её заново.'],
            ['form_key', 'required', 'message' => 'Форма устарела: откройте её заново.'],
            ['name', 'trim'],
            ['name', 'required', 'message' => 'Укажите название услуги.'],
            ['name', 'string', 'max' => 255],
            [['cms_company_id', 'cms_user_id'], 'filter', 'filter' => static fn($value) => (int)$value ?: null],
            // Only a client the employee sees, the same rule as the choice in the form.
            ['cms_company_id', 'validateClient', 'params' => ['class' => CmsCompany::class, 'message' => 'Компания не найдена или вам недоступна.']],
            ['cms_user_id', 'validateClient', 'params' => ['class' => CmsUser::class, 'message' => 'Клиент не найден или вам недоступен.']],
            ['cms_company_id', 'validateOneClient', 'skipOnEmpty' => false],
        ];
    }

    public function validateClient($attribute, $params)
    {
        $class = $params['class'];
        if (!$class::find()->forManager()->andWhere([$class::tableName() . '.id' => (int)$this->$attribute])->exists()) {
            $this->addError($attribute, $params['message']);
        }
    }

    public function validateOneClient($attribute)
    {
        if (!$this->cms_company_id && !$this->cms_user_id) {
            $this->addError($attribute, 'Выберите клиента: компанию или частное лицо.');
        } elseif ($this->cms_company_id && $this->cms_user_id) {
            $this->addError($attribute, 'Выберите одного клиента: компанию или частное лицо.');
        }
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
            $this->addError('name', $e->getMessage());
        }
    }

    /**
     * Creates the service with its account, or finds those the same form created before. Submits of one form go one by one
     * (a named lock of its key): at the same moment they would meet on the rows of one client (saving a service recounts
     * the protection of the client) and the database would drop one of them as a deadlock instead of answering «created».
     */
    public function perform(): void
    {
        $db = Yii::$app->db;
        $lock = 'ai-' . $this->form_key;
        if ((int)$db->createCommand('SELECT GET_LOCK(:k, 15)', [':k' => $lock])->queryScalar() !== 1) {
            throw new UserException('Форма уже отправляется. Подождите и обновите список услуг.');
        }
        try {
            $this->create();
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:k)', [':k' => $lock])->queryScalar();
        }
    }

    private function create(): void
    {
        if ($this->findCreated()) {
            return;
        }
        try {
            Yii::$app->db->transaction(function () {
                $typeId = UnitCrm::dealTypeId(true);
                $type = CmsDealType::findOne($typeId);
                $deal = new CmsDeal();
                $deal->loadDefaultValues();
                $deal->setAttributes(['cms_deal_type_id' => $typeId, 'cms_company_id' => $this->cms_company_id, 'cms_user_id' => $this->cms_user_id,
                    'name' => $this->name, 'is_active' => 1, 'is_periodic' => (int)$type->is_periodic, 'period' => $type->period,
                    'amount' => 0, 'start_at' => time(), 'description' => ''], false);
                if (!$deal->save()) {
                    throw new UserException('Услуга не создана: ' . implode(' ', $deal->getFirstErrors()));
                }
                $connect = new UnitForm(['scenario' => UnitForm::CONNECT, 'deal' => $deal, 'openKey' => (string)$this->form_key]);
                $connect->perform();
                $this->deal = $deal;
                $this->accountId = (int)$connect->account()['id'];
            });
        } catch (UnitAccountOpenedException $e) {
            // The unique key of the account is the last guard: the service of the other submit stays, this one is rolled back.
            if (!$this->findCreated()) {
                throw $e;
            }
        }
    }

    private function findCreated(): bool
    {
        $account = UnitAccount::byOpenKey((string)$this->form_key);
        $deal = $account ? CmsDeal::findOne((int)$account['cms_deal_id']) : null;
        if (!$deal) {
            return false;
        }
        if (!UnitCrm::canManage($deal)) {
            throw new UserException('Форма устарела: откройте её заново.');
        }
        $this->deal = $deal;
        $this->accountId = (int)$account['id'];
        $this->repeated = true;
        return true;
    }
}
