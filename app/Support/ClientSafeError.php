<?php

namespace App\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Decides what a caught exception may tell the client.
 *
 * Business rules in this application are raised as plain exceptions with user-facing text
 * (for example "Registration has expired."), and those messages stay visible. Anything else,
 * such as a database, filesystem, framework or PHP runtime failure, is replaced by a generic
 * message with an incident reference, because its text can carry SQL, bound record values,
 * connection details or internal paths. The diagnostic log entry records only the exception
 * type, codes and reference, never the message text.
 */
final readonly class ClientSafeError
{
    /**
     * Exception classes the application throws on purpose with user-facing text. Subclasses
     * (for example QueryException, a RuntimeException) are deliberately not included.
     *
     * @var list<class-string<Throwable>>
     */
    private const DOMAIN_EXCEPTION_CLASSES = [
        \Exception::class,
        \RuntimeException::class,
        \InvalidArgumentException::class,
        \LogicException::class,
        \UnexpectedValueException::class,
        \DomainException::class,
    ];

    public const GENERIC_MESSAGE = 'The request could not be completed because of an unexpected server error.';

    private function __construct(
        public string $message,
        public int $status,
        public ?string $reference,
    ) {}

    /**
     * Build the client-facing message and status for a caught exception. A business-rule
     * exception keeps its message and the endpoint's usual status; any other failure gets a
     * generic message, a 500 status and a logged incident reference.
     */
    public static function from(Throwable $failure, int $domainStatus = 422): self
    {
        if (self::isClientSafe($failure)) {
            return new self($failure->getMessage(), $domainStatus, null);
        }

        $reference = strtoupper(Str::random(12));

        Log::error('Unexpected request failure.', self::diagnosticContext($failure, $reference));

        return new self(self::GENERIC_MESSAGE.' Reference: '.$reference.'.', 500, $reference);
    }

    /**
     * A message is safe to show when it was written for users: validation, authorization and
     * deliberate HTTP errors, or a plain domain exception thrown by application code.
     */
    public static function isClientSafe(Throwable $failure): bool
    {
        if ($failure instanceof ValidationException
            || $failure instanceof AuthorizationException
            || $failure instanceof HttpExceptionInterface) {
            return true;
        }

        if (! self::wasThrownByApplicationCode($failure)) {
            return false;
        }

        return in_array($failure::class, self::DOMAIN_EXCEPTION_CLASSES, true)
            || str_starts_with($failure::class, 'App\\');
    }

    private static function wasThrownByApplicationCode(Throwable $failure): bool
    {
        $file = str_replace('\\', '/', $failure->getFile());
        $applicationPath = rtrim(str_replace('\\', '/', app_path()), '/').'/';

        return str_starts_with($file, $applicationPath);
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function diagnosticContext(Throwable $failure, string $reference): array
    {
        $request = app()->bound('request') ? request() : null;

        return [
            'incident' => $reference,
            'exception_type' => $failure::class,
            'exception_code' => (string) $failure->getCode(),
            'sqlstate' => $failure instanceof QueryException ? ($failure->errorInfo[0] ?? null) : null,
            'driver_code' => $failure instanceof QueryException ? ($failure->errorInfo[1] ?? null) : null,
            'route' => $request?->route()?->getName(),
            'origin' => basename($failure->getFile()).':'.$failure->getLine(),
        ];
    }
}
