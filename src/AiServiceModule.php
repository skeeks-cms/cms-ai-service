<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * Administration sections of the SkeekS AI service: «SkeekS AI» of the group «Услуги» (unit accounts of services) and
 * the journal of units, shown as its tab and as the tab of a service card. The menu item exists only where the project
 * set up units (params cmsAi.units, src/config/web.php); without them the sections answer 404.
 */
class AiServiceModule extends \yii\base\Module
{
    public $controllerNamespace = 'skeeks\cms\ai\service\controllers';
}
