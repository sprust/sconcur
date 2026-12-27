<?php

declare(strict_types=1);

namespace SConcur\Exceptions\HttpClient;

use LogicException;

/**
 * Raised when HttpClientOptions is constructed with an invalid (negative) numeric option.
 */
class InvalidHttpClientOptionException extends LogicException
{
}
