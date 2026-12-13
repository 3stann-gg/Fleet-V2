<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stores driver photos, profile photos and ordinary trip-log proofs.
 *
 * With UPLOADED_PHOTO_STORAGE=database (the default) the image bytes live in the
 * private_trip_proofs table under a "db:" reference, so they survive container
 * redeploys. With "public" they stay on the public disk for local development.
 * Either way they are served only through authorized controller routes.
 */
final class UploadedPhotoStorage
{
    public const MAX_KIB = 5120;

    private const PATH_PATTERN = '/\A(?:db:)?(?:drivers|profile-photos|trip-logs\/(?:logbook|arrival|delivery))\/[A-Za-z0-9._-]+\z/';

    public static function isStoredPhoto(mixed $path): bool
    {
        return is_string($path) && preg_match(self::PATH_PATTERN, $path) === 1;
    }

    public static function usesDatabase(): bool
    {
        return config('filesystems.uploaded_photos') !== 'public';
    }

    public function store(UploadedFile $file, string $directory): string
    {
        if (! self::usesDatabase()) {
            $path = $file->store($directory, 'public');

            if (! is_string($path) || ! self::isStoredPhoto($path)) {
                throw new RuntimeException('The photo could not be stored.');
            }

            return $path;
        }

        $reference = 'db:'.$file->hashName($directory);
        $bytes = $file->get();

        if (! self::isStoredPhoto($reference) || ! is_string($bytes) || strlen($bytes) > self::MAX_KIB * 1024) {
            throw new RuntimeException('Invalid photo path or size.');
        }

        DB::table('private_trip_proofs')->insert([
            'path' => $reference,
            'mime' => PrivateTripProofStorage::imageMime($bytes),
            'contents' => base64_encode($bytes),
        ]);

        return $reference;
    }

    public function delete(?string $path): void
    {
        if (! self::isStoredPhoto($path)) {
            return;
        }

        if (str_starts_with($path, 'db:')) {
            DB::table('private_trip_proofs')->where('path', $path)->delete();

            return;
        }

        Storage::disk('public')->delete($path);
    }

    public function response(?string $path): StreamedResponse
    {
        abort_unless(self::isStoredPhoto($path), 404);

        if (str_starts_with($path, 'db:')) {
            return app(PrivateTripProofStorage::class)->response($path);
        }

        $disk = Storage::disk('public');
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
