<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\assets;

use skeeks\cms\assets\admin\CrmContactsAsset;
use skeeks\cms\base\AssetBundle;

/** The tab «Переписка клиента» of a service card (ClientCrmActions). */
class ClientViewAsset extends AssetBundle
{
    public $sourcePath = '@skeeks/cms/ai/service/assets/src';
    public $css = ['client-view.css'];
    public $depends = [CrmContactsAsset::class];
}
