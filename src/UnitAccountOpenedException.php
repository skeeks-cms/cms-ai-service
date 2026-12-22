<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/** The key of a form already opened an account of another service (UnitAccount::open): the form was sent twice. */
final class UnitAccountOpenedException extends \RuntimeException
{
}
