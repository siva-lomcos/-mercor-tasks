<?php

declare(strict_types=1);

namespace Dawn\PayrollLeave\Exceptions;

use RuntimeException;

class IdempotencyConflictException extends RuntimeException
{
}
