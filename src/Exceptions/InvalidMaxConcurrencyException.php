<?php

declare(strict_types=1);

namespace SConcur\Exceptions;

use LogicException;

/**
 * A WaitGroup was created with a negative maxConcurrency. Zero is not this: zero means
 * unlimited concurrency.
 */
class InvalidMaxConcurrencyException extends LogicException
{
}
