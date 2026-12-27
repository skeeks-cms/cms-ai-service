<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsLead;
use skeeks\cms\widgets\admin\CrmCardBlocksWidget;
use yii\base\BootstrapInterface;
use yii\base\Event;

/**
 * The CRM side of the SkeekS AI service in the administration (step У2-4): the block «SkeekS AI» of the service card
 * and the windows of the unit account as hidden actions of the services section. Web applications only; the core
 * knows nothing of the package (CrmCardBlocksWidget::EVENT_BLOCKS — also the block of a deal made from a request, ClientCrmActions::leadBlock; AdminCmsDealController::$actionsMap through the DI
 * container, keeping whatever the project put there).
 */
final class UnitCrmBootstrap implements BootstrapInterface
{
    public function bootstrap($app)
    {
        if (!$app instanceof \yii\web\Application) {
            return;
        }
        if (class_exists(CrmCardBlocksWidget::class)) {
            Event::on(CrmCardBlocksWidget::class, CrmCardBlocksWidget::EVENT_BLOCKS, static function ($event) {
                if ($event->owner instanceof CmsLead && $event->position === CrmCardBlocksWidget::POSITION_ASIDE && ($html = SiteTalkAfter::cardBlock($event->owner)) !== '') {
                    // A request from skeeks-site.ru: where the person waits for the link to his site.
                    $event->blocks['skeeks-site-answer'] = $html;
                    $event->priority['skeeks-site-answer'] = 40;
                }
                if ($event->owner instanceof CmsDeal && $event->position === CrmCardBlocksWidget::POSITION_MAIN) {
                    $html = UnitCrmActions::block($event->owner);
                    if ($html !== '') {
                        $event->blocks['skeeks-ai-units'] = $html;
                        $event->priority['skeeks-ai-units'] = 50;
                    }
                } elseif ($event->owner instanceof CmsLead && ($html = ClientCrmActions::leadBlock($event->owner)) !== '') {
                    // A request of a person from the site: whether he is let in, and the window to do it (step К1-5).
                    $event->blocks['skeeks-ai-access'] = $html;
                    $event->priority['skeeks-ai-access'] = 50;
                }
            });
        }
        $class = \skeeks\cms\controllers\AdminCmsDealController::class;
        if (class_exists($class)) {
            $definition = \Yii::$container->getDefinitions()[$class] ?? [];
            $definition['actionsMap'] = \yii\helpers\ArrayHelper::merge(UnitCrmActions::actionsMap(), $definition['actionsMap'] ?? []);
            \Yii::$container->set($class, $definition);
        }
    }
}
