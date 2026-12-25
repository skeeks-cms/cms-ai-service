<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\assets;

use skeeks\cms\backend\assets\BackendUiAsset;
use skeeks\cms\base\AssetBundle;

/** «Разговоры на SkeekS Сайт» above the list of the section «SkeekS AI» (SiteTalkView). */
class SiteTalkAsset extends AssetBundle
{
    public $sourcePath = '@skeeks/cms/ai/service/assets/src';
    public $css = ['site-talk.css'];
    public $depends = [BackendUiAsset::class];
}
