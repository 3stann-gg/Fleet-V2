<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PrivateTripProofStorage
{
    public const MAX_KIB = 1024;

    public const LEGACY_MAX_KIB = 5120;

    public const FIELDS = ['logbook' => 'logbook_photo', 'arrival' => 'arrival_proof_photo', 'delivery' => 'delivery_proof_photo'];

    public static function isPrivate(mixed $path): bool
    {
        return is_string($path) && preg_match('/\A(?:db:)?log[12]-trip-logs\/(?:logbook|arrival|delivery)\/[A-Za-z0-9._-]+\z/', $path) === 1;
    }

    public function store(string $path, string $bytes, int $maxKib = self::MAX_KIB): string
    {
        if (! self::isPrivate($path) || str_starts_with($path, 'db:') || strlen($bytes) > $maxKib * 1024) {
            throw new RuntimeException('Invalid private proof path or size.');
        }
        $mime = self::imageMime($bytes);
        $reference = 'db:'.$path;
        DB::table('private_trip_proofs')->insert(['path' => $reference, 'mime' => $mime, 'contents' => base64_encode($bytes)]);

        return $reference;
    }

    public static function imageMime(string $bytes): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || @getimagesizefromstring($bytes) === false) {
            throw new RuntimeException('Invalid private proof image.');
        }

        return $mime;
    }

    public function response(string $reference): StreamedResponse
    {
        $record = DB::table('private_trip_proofs')->useWritePdo()->where('path', $reference)->first();
        abort_if($record === null, 404);
        $bytes = base64_decode($record->contents, true);
        abort_unless($bytes !== false && in_array($record->mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        return response()->stream(static function () use ($bytes): void {
            echo $bytes;
        }, 200, ['Content-Type' => $record->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
