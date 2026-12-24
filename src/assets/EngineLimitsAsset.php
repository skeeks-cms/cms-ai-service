<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\assets;

use skeeks\cms\backend\assets\BackendUiAsset;
use skeeks\cms\base\AssetBundle;

/** «Лимиты подключений» above the list of the section «SkeekS AI» (EngineLimitsView). */
class EngineLimitsAsset extends AssetBundle
{
    public $sourcePath = '@skeeks/cms/ai/service/assets/src';
    public $css = ['engine-limits.css'];
    public $depends = [BackendUiAsset::class];
}
