<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/** The person is signed in, but the door of SkeekS AI is not open to him yet (Clients): his screen is «Доступ скоро откроется». */
final class DoorClosedException extends \yii\web\ForbiddenHttpException
{
}
