<?php

namespace App\Exceptions\Clinical1;

use RuntimeException;

final class StatusWebhookFailure extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}
