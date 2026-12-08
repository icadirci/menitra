<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Support\Media\TenantMediaPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Images of platform records on the `media` disk, outside every tenant
 * prefix: platform/shop/{uuid}.{ext} (shop products) and
 * platform/blog/{uuid}.{ext} (blog covers, body images, CTA images). Same
 * checks as tenant images: sniffed MIME type, re-encoded with gd.
 */
final class PlatformMedia
{
    public const string DIRECTORY = 'platform/shop';

    public const string BLOG_DIRECTORY = 'platform/blog';

    /** @var list<string> */
    private const array DIRECTORIES = [self::DIRECTORY, self::BLOG_DIRECTORY];

    public function __construct(private readonly ImageNormalizer $images) {}

    public function store(UploadedFile $file, string $directory = self::DIRECTORY): string
    {
        if (! in_array($directory, self::DIRECTORIES, true)) {
            throw new RuntimeException('Unknown platform media directory.');
        }

        $this->images->normalize($file, MediaType::Item);

        $path = $file->storePubliclyAs($directory, TenantMediaPath::fileName($file), TenantMediaPath::DISK);

        return $path === false ? throw new RuntimeException('The image could not be stored.') : $path;
    }

    public function deleteAfterCommit(?string $path): void
    {
        if ($path !== null && self::owns($path)) {
            DB::afterCommit(fn () => Storage::disk(TenantMediaPath::DISK)->delete($path));
        }
    }

    public static function owns(string $path): bool
    {
        foreach (self::DIRECTORIES as $directory) {
            if (preg_match('#^'.preg_quote($directory, '#').'/[0-9a-f-]{36}\.(jpg|png|webp)$#D', $path) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function ownsIn(string $path, string $directory): bool
    {
        return str_starts_with($path, $directory.'/') && self::owns($path);
    }

    public static function url(string $path): string
    {
        return Storage::disk(TenantMediaPath::DISK)->url($path);
    }
}
