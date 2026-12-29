<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use yii\web\ConflictHttpException;

/** The person has not agreed to the documents in force (ClientTerms); the interface answers with the code `terms_required`. */
final class TermsRequiredException extends ConflictHttpException
{
}
