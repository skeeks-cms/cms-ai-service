<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\models;

use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\base\ActiveRecord;
use skeeks\cms\models\CmsDeal;

/**
 * An entry of the unit journal for the standard lists (read only; written by UnitAccount).
 *
 * @property int         $id
 * @property int         $account_id
 * @property string      $kind
 * @property int         $amount
 * @property int         $balance_after
 * @property int|null    $run_id
 * @property int|null    $site_id
 * @property int|null    $ai_project_id
 * @property int|null    $user_id
 * @property string|null $engine
 * @property string|null $model
 * @property string|null $basis
 * @property int|null    $bill_id
 * @property string|null $comment
 * @property int|null    $created_by
 * @property int         $created_at
 *
 * @property AiUnitAccount|null $account
 * @property CmsDeal|null       $deal
 */
class AiUnitEntry extends ActiveRecord
{
    use ReadOnlyUnitRecord;

    public static function tableName()
    {
        return UnitAccount::ENTRY;
    }

    public static function find()
    {
        return new AiUnitEntryQuery(static::class);
    }

    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), [
            'account_id' => 'Счёт юнитов', 'kind' => 'Запись', 'amount' => 'Юнитов', 'balance_after' => 'Остаток после записи',
            'source' => 'Ключ записи', 'run_id' => 'Поручение', 'site_id' => 'Сайт', 'ai_project_id' => 'Проект', 'user_id' => 'Человек', 'engine' => 'Подключение',
            'model' => 'Модель', 'tokens_input' => 'Вход, токенов', 'tokens_cached' => 'Из них из кеша', 'tokens_output' => 'Выход, токенов',
            'images' => 'Картинок', 'rate_input' => 'Вес входа', 'rate_cached' => 'Вес кеша', 'rate_output' => 'Вес выхода',
            'rate_factor' => 'Поправка', 'basis' => 'Основание расчёта', 'tariff' => 'Тариф', 'term_end' => 'Срок до', 'bill_id' => 'Счёт на оплату',
            'comment' => 'Комментарий', 'created_by' => 'Кто записал', 'created_at' => 'Когда',
        ]);
    }

    public function gridAutoColumnsExcluded(): array
    {
        return ['source'];
    }

    public function getAccount()
    {
        return $this->hasOne(AiUnitAccount::class, ['id' => 'account_id']);
    }

    public function getDeal()
    {
        return $this->hasOne(CmsDeal::class, ['id' => 'cms_deal_id'])->via('account');
    }

    public function asText()
    {
        return $this->getKindName() . ' №' . $this->id;
    }

    public function getKindName(): string
    {
        return UnitCrm::KIND_NAMES[$this->kind] ?? (string)$this->kind;
    }

    /** What the amount was counted from: tokens and weights of a debit, the tariff and the term of a grant, the bill. */
    public function getBasisText(): string
    {
        $n = static fn($value): string => number_format((int)$value, 0, ',', ' ');
        if ($this->kind === 'debit') {
            if ($this->basis === 'time') {
                return 'оценка по времени (движок не сообщил расход)';
            }
            $text = 'вход ' . $n($this->tokens_input) . ', кеш ' . $n($this->tokens_cached) . ', выход ' . $n($this->tokens_output)
                . ((int)$this->images ? ', картинок ' . (int)$this->images : '');
            if ($this->rate_input !== null) {
                $text .= '; веса ' . (float)$this->rate_input . ' / ' . (float)$this->rate_cached . ' / ' . (float)$this->rate_output
                    . ($this->rate_factor !== null && (float)$this->rate_factor !== 1.0 ? ' × ' . (float)$this->rate_factor : '');
            }
            return $text;
        }
        return implode('; ', array_filter([
            $this->kind === 'grant' && $this->tariff ? 'тариф ' . UnitCrm::tariffName($this->tariff) : null,
            $this->kind === 'grant' && $this->term_end ? 'до ' . UnitAccount::format('d.m.Y', (int)$this->term_end) : null,
            $this->bill_id ? 'счёт №' . (int)$this->bill_id : null,
        ]));
    }
}
