<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use yii\base\Model;
use yii\web\HttpException;

/**
 * One setting of a client's SkeekS AI service from its card (step К1-2): a site opened to it, a site taken back, one more free build of the first site. As UnitForm it works when it validates for a submit (`$commit`); a refusal of Clients is an error of the form.
 */
final class ClientForm extends Model
{
    public const OPEN_SITE = 'open-site';
    public const CLOSE_SITE = 'close-site';
    public const ALLOW_BUILD = 'allow-build';

    public $site;

    public ?CmsDeal $deal = null;
    public bool $commit = false;

    public function formName()
    {
        return 'AiClient';
    }

    public function scenarios()
    {
        // The site to take back and the build to allow come with the address of the window, not from the form.
        return [self::OPEN_SITE => ['site'], self::CLOSE_SITE => [], self::ALLOW_BUILD => []];
    }

    public function attributeLabels()
    {
        return ['site' => 'Сайт'];
    }

    public function rules()
    {
        return [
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
                self::OPEN_SITE => Clients::openSite($deal, (string)$this->site),
                self::CLOSE_SITE => Clients::closeSite($deal, (string)$this->site),
                self::ALLOW_BUILD => RunWork::get()->allow($deal, (int)$this->site),
            };
        } catch (HttpException $e) {
            $this->addError('site', $e->getMessage());
        }
    }
}
