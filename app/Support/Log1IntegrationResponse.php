<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class Log1IntegrationResponse
{
    public const REQUEST_ID = 'log1_request_id';

    public static function requestId(Request $request): string
    {
        $requestId = $request->attributes->get(self::REQUEST_ID);
        if (! is_string($requestId)) {
            $requestId = (string) Str::uuid();
            $request->attributes->set(self::REQUEST_ID, $requestId);
        }

        return $requestId;
    }

    public static function error(Request $request, int $status, string $code, string $message): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
                'request_id' => self::requestId($request),
            ],
        ], $status);
    }

    public static function prepare(Response $response, string $requestId): Response
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Request-ID', $requestId);

        return $response;
    }
}
