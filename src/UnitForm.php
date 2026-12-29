<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use Yii;
use yii\base\InvalidArgumentException;
use yii\base\Model;
use yii\base\UserException;
use yii\db\Query;

/**
 * One operation on the unit account of a service from its card (step У2-4): connect, grant, top-up, correction,
 * refund for a run, bind and unbind a project. The scenario is the operation.
 *
 * The operation is done when the form validates for a submit (`$commit`, set by the window action right before the
 * validation of a submit): business refusals of UnitAccount (a top-up after the end of the term, a refund over the
 * debit, a project of another service) become errors of the form instead of a failed request. A grant, a top-up and a
 * correction carry the key issued when the form opened (UnitAccount::formKey(), a hidden field): the same form sent
 * twice writes one entry. Every operation that changed the account writes a line into the feed of the service.
 */
final class UnitForm extends Model
{
    public const CONNECT = 'connect';
    public const GRANT = 'grant';
    public const TOPUP = 'topup';
    public const ADJUST = 'adjust';
    public const REFUND = 'refund';
    public const BIND = 'bind';
    public const UNBIND = 'unbind';
    public const PARALLEL = 'parallel';
    /** The browser's side of `when` «no tariff chosen» of the grant form (the field of formName() AiUnits). */
    private const NO_TARIFF = "function () { var t = document.getElementById('aiunits-tariff'); return !t || !t.value; }";

    public $form_key;
    public $tariff = '';
    public $units;
    public $end_date;
    public $remainder = 'cap';
    public $bill_id;
    public $comment;
    public $amount;
    public $run_id;
    public $site_id;
    public $parallel;
    public $pictures;
    public $storage;
    public $server;

    /** @var CmsDeal */
    public $deal;
    /** The key of the form that creates the service together with its account (UnitServiceForm); connect only. */
    public ?string $openKey = null;
    /** Set by the window action for a submit: validation then does the operation. */
    public bool $commit = false;
    /** The entry written (or found by the key) by the operation. */
    public ?array $entry = null;
    public ?int $now = null;
    public ?int $userId = null;

    public function formName()
    {
        return 'AiUnits';
    }

    public function init()
    {
        parent::init();
        $this->form_key ??= UnitAccount::formKey();
    }

    public function scenarios()
    {
        return [
            self::CONNECT => [],
            self::GRANT => ['form_key', 'tariff', 'units', 'end_date', 'remainder', 'bill_id', 'comment'],
            self::TOPUP => ['form_key', 'units', 'bill_id', 'comment'],
            self::ADJUST => ['form_key', 'amount', 'comment'],
            self::REFUND => ['amount', 'comment'],
            self::BIND => ['site_id'],
            self::UNBIND => [],
            self::PARALLEL => ['parallel', 'pictures', 'storage', 'server'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'tariff' => 'Тариф', 'units' => 'Юнитов', 'end_date' => 'Услуга действует до', 'remainder' => 'Остаток текущего срока',
            'bill_id' => 'Счёт на оплату', 'comment' => 'Комментарий', 'amount' => 'Юнитов', 'site_id' => 'Проект', 'server' => 'Сервер', 'parallel' => 'Поручений одновременно', 'pictures' => 'Картинок в сутки', 'storage' => 'Место, МБ',
        ];
    }

    public function rules()
    {
        $integer = static fn($value) => is_string($value) ? preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value) : $value;
        return [
            [['units', 'amount'], 'filter', 'filter' => $integer],
            ['form_key', 'match', 'pattern' => '/^form:[0-9a-f]{32}$/D', 'message' => 'Форма устарела: откройте её заново.'],
            ['form_key', 'required', 'message' => 'Форма устарела: откройте её заново.'],
            ['tariff', 'in', 'range' => array_merge([''], array_map('strval', array_keys(UnitCrm::tariffs()))), 'message' => 'Такого тарифа нет.'],
            ['units', 'required', 'on' => self::TOPUP, 'message' => 'Укажите, сколько юнитов докупить.'],
            // `when` is the server's only: without whenClient the browser demanded the fields with a tariff chosen too.
            ['units', 'required', 'on' => self::GRANT, 'when' => fn() => (string)$this->tariff === '', 'whenClient' => self::NO_TARIFF, 'message' => 'Выберите тариф или укажите свой объём.'],
            // Numbers are checked on the server only: the browser would refuse «10 000 000» before the filter drops the spaces.
            // The range is a rule of its own, skipped after «not an integer» (skipOnError): Yii's NumberValidator compares a
            // non-number too, and «3 млн» also got «не должно превышать 1000000000000» next to «Целое число юнитов».
            ['units', 'integer', 'message' => 'Целое число юнитов.', 'enableClientValidation' => false],
            ['units', 'integer', 'min' => 1, 'max' => 1000000000000, 'tooSmall' => 'Не меньше одного юнита.', 'tooBig' => 'Не больше триллиона юнитов.', 'enableClientValidation' => false],
            ['end_date', 'required', 'on' => self::GRANT, 'when' => fn() => (string)$this->tariff === '', 'whenClient' => self::NO_TARIFF, 'message' => 'Для своего объёма укажите, до какого дня действует услуга.'],
            ['end_date', 'date', 'format' => 'php:Y-m-d', 'message' => 'Не похоже на дату.'],
            ['end_date', function ($attribute) {
                $day = UnitAccount::parseDay((string)$this->$attribute);
                if ($day === null || UnitAccount::endOfDay($day) < ($this->now ?? time())) {
                    $this->addError($attribute, 'Дата окончания не может быть в прошлом.');
                }
            }],
            ['remainder', 'in', 'range' => UnitAccount::REMAINDER],
            ['bill_id', 'integer'],
            ['bill_id', function ($attribute) {
                if (!array_key_exists((int)$this->$attribute, $this->bills())) {
                    $this->addError($attribute, 'Это счёт другой услуги.');
                }
            }],
            ['comment', 'string', 'max' => 1000],
            ['comment', 'required', 'on' => [self::ADJUST, self::REFUND], 'message' => 'Напишите, почему.'],
            ['amount', 'required', 'on' => self::ADJUST, 'message' => 'Укажите, сколько прибавить (или убавить со знаком минус).'],
            ['amount', 'integer', 'on' => self::ADJUST, 'message' => 'Целое число юнитов, со знаком минус — убавить.', 'enableClientValidation' => false],
            ['amount', 'compare', 'compareValue' => 0, 'operator' => '!=', 'type' => 'number', 'on' => self::ADJUST, 'message' => 'Корректировка на ноль ничего не меняет.', 'enableClientValidation' => false],
            ['amount', 'integer', 'on' => self::REFUND, 'message' => 'Целое число юнитов.', 'enableClientValidation' => false],
            ['amount', 'integer', 'min' => 1, 'on' => self::REFUND, 'tooSmall' => 'Не меньше одного юнита.', 'enableClientValidation' => false],
            ['parallel', 'integer', 'min' => 1, 'max' => 50, 'on' => self::PARALLEL, 'message' => 'Целое число поручений.', 'tooSmall' => 'Не меньше одного.', 'tooBig' => 'Не больше пятидесяти.'],
            ['pictures', 'integer', 'min' => 1, 'max' => 5000, 'on' => self::PARALLEL, 'message' => 'Целое число картинок.', 'tooSmall' => 'Не меньше одной.', 'tooBig' => 'Не больше пяти тысяч.'],
            ['storage', 'integer', 'min' => 100, 'max' => 1048576, 'on' => self::PARALLEL, 'message' => 'Целое число мегабайт.', 'tooSmall' => 'Не меньше 100 МБ.', 'tooBig' => 'Не больше 1 048 576 МБ (1 ТБ).'],
            ['server', 'in', 'range' => static fn() => array_keys(Servers::all()), 'on' => self::PARALLEL, 'message' => 'Такого сервера нет.'],
            ['site_id', 'required', 'on' => self::BIND, 'message' => 'Выберите проект.'],
            ['site_id', 'in', 'range' => fn() => array_map('strval', array_keys(UnitCrm::siteNames())), 'on' => self::BIND, 'message' => 'Такого проекта нет.'],
        ];
    }

    /** @return array bill id => text: bills of the service */
    public function bills(): array
    {
        if (!$this->deal) {
            return [];
        }
        $result = [];
        foreach ($this->deal->bills as $bill) {
            $result[(int)$bill->id] = '№' . $bill->id . ' от ' . UnitAccount::format('d.m.Y', (int)$bill->created_at)
                . ($bill->money ? ' на ' . $bill->money : '') . ($bill->paid_at ? ', оплачен' : ', не оплачен');
        }
        return $result;
    }

    public function account(): ?array
    {
        return $this->deal ? UnitCrm::account((int)$this->deal->id) : null;
    }

    /** The term end the grant sets: the chosen day, else by the tariff and the rule of the remainder. */
    public function grantEnd(): ?int
    {
        if ((string)$this->end_date !== '' && ($time = UnitAccount::parseDay((string)$this->end_date)) !== null) {
            return $time;
        }
        $tariff = UnitCrm::tariffs()[(string)$this->tariff] ?? null;
        $account = $this->account();
        if (!$tariff || !$account) {
            return null;
        }
        return UnitAccount::renewalEnd((int)$account['id'], $tariff['days'], (string)$this->remainder, $this->now);
    }

    public function grantAmount(): ?int
    {
        if ((string)$this->tariff !== '' && (string)$this->units === '') {
            return UnitCrm::tariffs()[(string)$this->tariff]['units'] ?? null;
        }
        return is_numeric($this->units) && (int)$this->units > 0 ? (int)$this->units : null;
    }

    /** The words of the grant before it is saved (UnitCrm::grantSummary), null while the form lacks data. */
    public function grantSummary(): ?string
    {
        $account = $this->account();
        $amount = $this->grantAmount();
        $end = $this->grantEnd();
        if (!$account || !$amount || !$end) {
            return null;
        }
        return UnitCrm::grantSummary($account, $amount, $end, in_array($this->remainder, UnitAccount::REMAINDER, true) ? $this->remainder : 'cap', $this->now);
    }

    public function afterValidate()
    {
        parent::afterValidate();
        if (!$this->commit || $this->hasErrors()) {
            return;
        }
        try {
            $this->perform();
        } catch (UserException|InvalidArgumentException $e) {
            $this->addError($this->errorAttribute(), $e->getMessage());
        }
    }

    /** Does the operation in one transaction with its line in the feed of the service. */
    public function perform(): void
    {
        if (!$this->deal) {
            throw new InvalidArgumentException('No service.');
        }
        $userId = $this->userId ?? (Yii::$app->has('user') && !Yii::$app->user->isGuest ? (int)Yii::$app->user->id : null);
        Yii::$app->db->transaction(function () use ($userId) {
            $scenario = $this->scenario;
            if ($scenario === self::CONNECT) {
                $existed = $this->account() !== null;
                $id = UnitAccount::open((int)$this->deal->id, $userId, $this->openKey);
                if (!$existed) {
                    $this->log('Подключён SkeekS AI: создан счёт юнитов №' . $id . ', пока без юнитов.');
                }
                return;
            }
            $account = $this->account();
            if (!$account) {
                throw new UserException('SkeekS AI в этой услуге не подключён.');
            }
            $id = (int)$account['id'];
            switch ($scenario) {
                case self::GRANT:
                    $amount = $this->grantAmount();
                    $end = $this->grantEnd();
                    if (!$amount || !$end) {
                        throw new UserException('Выберите тариф или укажите объём и дату окончания.');
                    }
                    $summary = UnitCrm::grantSummary($account, $amount, $end, (string)$this->remainder, $this->now);
                    $tariff = UnitCrm::tariffs()[(string)$this->tariff] ?? null;
                    $this->entry = UnitAccount::grant($id, $amount, (string)$this->form_key, ['termEnd' => $end,
                        'tariff' => $tariff ? $tariff['code'] : null, 'remainder' => (string)$this->remainder,
                        'billId' => $this->bill_id ? (int)$this->bill_id : null, 'comment' => $this->comment, 'userId' => $userId,
                        'now' => $this->now ?? time()]);
                    $this->logOnce('Начисление юнитов SkeekS AI' . ($tariff ? ' по тарифу «' . $tariff['name'] . '»' : '') . '. ' . $summary);
                    break;
                case self::TOPUP:
                    $this->entry = UnitAccount::topup($id, (int)$this->units, (string)$this->form_key,
                        ['billId' => $this->bill_id ? (int)$this->bill_id : null, 'comment' => $this->comment, 'userId' => $userId, 'now' => $this->now ?? time()]);
                    $this->logOnce('Докуплено ' . UnitCrm::units((int)$this->units) . ' юнитов SkeekS AI, срок прежний.');
                    break;
                case self::ADJUST:
                    $this->entry = UnitAccount::adjust($id, (int)$this->amount, (string)$this->form_key, (string)$this->comment, $userId);
                    $this->logOnce('Корректировка юнитов SkeekS AI: ' . ((int)$this->amount > 0 ? '+' : '') . UnitCrm::units((int)$this->amount)
                        . '. ' . trim((string)$this->comment));
                    break;
                case self::REFUND:
                    $this->entry = UnitAccount::refund($id, (int)$this->run_id, (string)$this->amount === '' ? null : (int)$this->amount,
                        (string)$this->comment, $userId);
                    $this->logOnce('Возвращено ' . UnitCrm::units((int)$this->entry['amount']) . ' юнитов SkeekS AI за поручение №'
                        . (int)$this->run_id . '. ' . trim((string)$this->comment));
                    break;
                case self::BIND:
                    $site = (int)$this->site_id;
                    $bound = in_array($site, UnitAccount::projects($id), true);
                    UnitAccount::bindProject($id, $site, $userId);
                    if (!$bound) {
                        $this->log('Проект «' . (UnitCrm::siteNames()[$site] ?? $site) . '» тратит юниты SkeekS AI этой услуги.');
                    }
                    break;
                case self::PARALLEL:
                    // Under the lock orders of the service are taken with: none is accepted between the old numbers and the new ones.
                    $account = UnitAccount::lock($id);
                    $own = $said = [];
                    foreach (['parallel' => 'поручений одновременно', 'pictures' => 'картинок в сутки', 'storage' => 'место, МБ'] as $key => $what) {
                        $value = (string)$this->$key === '' ? null : (int)$this->$key;
                        if ($value !== (isset($account[$key]) ? (int)$account[$key] : null)) {
                            $own[$key] = $value;
                            $said[] = $what . ' — ' . ($value ?? 'по тарифу');
                        }
                    }
                    if ($own) {
                        Yii::$app->db->createCommand()->update(UnitAccount::ACCOUNT, $own, ['id' => $id])->execute();
                        $this->log('Пределы SkeekS AI: ' . implode(', ', $said) . '.');
                    }
                    if (Servers::many() && (string)$this->server !== '' && (string)$this->server !== ($account['server'] ?? Servers::MAIN)) {
                        Servers::set($account, (string)$this->server);
                        $this->log('SkeekS AI: сервер услуги — «' . Servers::name((string)$this->server) . '», страна: ' . Servers::countryName(Servers::get((string)$this->server)['country']) . '.');
                    }
                    break;
                case self::UNBIND:
                    $site = (int)$this->site_id;
                    if (in_array($site, UnitAccount::projects($id), true)) {
                        UnitAccount::unbindProject($id, $site);
                        $this->log('Проект «' . (UnitCrm::siteNames()[$site] ?? $site) . '» больше не тратит юниты этой услуги: '
                            . 'начатые чаты доработают за её счёт, новые чаты проекта не примут поручений без другой услуги.');
                    }
                    break;
                default:
                    throw new InvalidArgumentException("Unknown operation $scenario.");
            }
        });
    }

    /** The debit of the run on this account, null without one. */
    public function runDebit(): ?array
    {
        $account = $this->account();
        return $account && $this->run_id ? UnitAccount::entry((int)$account['id'], 'run:' . (int)$this->run_id) : null;
    }

    public function runRefunded(): ?array
    {
        $account = $this->account();
        return $account && $this->run_id ? UnitAccount::entry((int)$account['id'], 'refund:' . (int)$this->run_id) : null;
    }

    private function errorAttribute(): string
    {
        switch ($this->scenario) {
            case self::GRANT:
            case self::TOPUP:
                return 'units';
            case self::ADJUST:
            case self::REFUND:
                return 'amount';
            case self::BIND:
                return 'site_id';
            case self::PARALLEL:
                return 'parallel';
        }
        return 'comment';
    }

    private function logOnce(string $text): void
    {
        if ($this->entry !== null && empty($this->entry['repeated'])) {
            $this->log($text);
        }
    }

    private function log(string $text): void
    {
        if (Yii::$app->has('dealAccess')) {
            Yii::$app->get('dealAccess')->writeDealLog($this->deal, mb_substr($text, 0, 2000));
        }
    }
}
