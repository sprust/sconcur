<?php

declare(strict_types=1);

namespace SConcur\Exceptions\HttpServer;

use RuntimeException;

/**
 * Raised when an incoming HTTP request cannot be decoded into a valid PSR-7 request
 * (for example, an invalid Host header or malformed URI).
 */
class InvalidRequestException extends RuntimeException
{
}
