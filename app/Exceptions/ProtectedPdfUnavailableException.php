<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A protected PDF could not be created or verified. The message is safe to show;
 * the stage names which step failed for the restricted log only.
 */
final class ProtectedPdfUnavailableException extends RuntimeException implements ShouldntReport
{
    public const MESSAGE = 'The password-protected PDF could not be created on this server. No file was created.';

    public function __construct(public readonly string $stage)
    {
        parent::__construct(self::MESSAGE);
    }
}
