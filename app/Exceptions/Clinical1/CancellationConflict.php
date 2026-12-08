<?php

namespace App\Exceptions\Clinical1;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class CancellationConflict extends ConflictHttpException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly string $disposition = 'BLOCKED',
        public readonly ?string $externalId = null,
    ) {
        parent::__construct($message);
    }
}
