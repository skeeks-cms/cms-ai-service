<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use yii\base\Model;
use yii\web\HttpException;

/**
 * One setting of a client's SkeekS AI service from its card (step К1-2): who of the company uses it, a site opened to it, a site taken
 * back. As UnitForm it works when it validates for a submit (`$commit`); a refusal of Clients is an error of the form.
 */
final class ClientForm extends Model
{
    public const PEOPLE = 'people';
    public const OPEN_SITE = 'open-site';
    public const CLOSE_SITE = 'close-site';

    public $people;
    public $site;

    public ?CmsDeal $deal = null;
    public bool $commit = false;

    public function formName()
    {
        return 'AiClient';
    }

    public function scenarios()
    {
        // The site to take back comes with the address of the window, not from the form.
        return [self::PEOPLE => ['people'], self::OPEN_SITE => ['site'], self::CLOSE_SITE => []];
    }

    public function attributeLabels()
    {
        return ['people' => 'Кто пользуется', 'site' => 'Сайт'];
    }

    public function rules()
    {
        return [
            ['people', 'required', 'on' => self::PEOPLE],
            ['people', 'in', 'range' => [Clients::ALL, Clients::CHOSEN], 'on' => self::PEOPLE],
            ['site', 'required', 'on' => self::OPEN_SITE, 'message' => 'Выберите сайт.'],
            ['site', 'string', 'max' => 64, 'on' => self::OPEN_SITE],
        ];
    }

    public function afterValidate()
    {
        parent::afterValidate();
        if (!$this->commit || $this->hasErrors() || !$this->deal) {
            return;
        }
        $deal = (int)$this->deal->id;
        try {
            match ($this->scenario) {
                self::PEOPLE => Clients::setPeople($deal, (string)$this->people),
                self::OPEN_SITE => Clients::openSite($deal, (string)$this->site),
                self::CLOSE_SITE => Clients::closeSite($deal, (string)$this->site),
            };
        } catch (HttpException $e) {
            $this->addError($this->scenario === self::PEOPLE ? 'people' : 'site', $e->getMessage());
        }
    }
}
