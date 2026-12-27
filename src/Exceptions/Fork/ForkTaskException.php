<?php

declare(strict_types=1);

namespace SConcur\Exceptions\Fork;

use RuntimeException;

class ForkTaskException extends RuntimeException
{
    public function __construct(
        public readonly string $taskKey,
        string $message,
        public readonly ?string $remoteClass = null,
        public readonly ?string $remoteTrace = null,
    ) {
        parent::__construct($message);
    }
}
