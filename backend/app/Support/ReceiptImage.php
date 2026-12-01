<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Receipt uploads are decoded and encoded again with GD before they are stored.
 * Only the pixels survive: metadata (EXIF, GPS) and anything appended to the file
 * (for example a script after the image data) are dropped.
 */
final class ReceiptImage
{
    /** Largest accepted image (width × height); decoding needs about 5 bytes per pixel. */
    public const MAX_PIXELS = 30_000_000;

    public static function reencode(string $path, string $mime): string
    {
        $limit = ini_get('memory_limit');
        if ($limit !== false && $limit !== '-1' && self::bytes($limit) < 384 * 1024 * 1024) {
            ini_set('memory_limit', '384M');
        }
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => false,
        };
        if ($image === false) {
            throw ValidationException::withMessages(['receipt' => __('Upload a valid JPEG, PNG, or WebP receipt image.')]);
        }
        if ($mime === 'image/jpeg') {
            $image = self::orient($image, $path);
        }
        if ($mime !== 'image/jpeg') {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        ob_start();
        try {
            $ok = match ($mime) {
                'image/jpeg' => imagejpeg($image, null, 90),
                'image/png' => imagepng($image, null, 6),
                'image/webp' => imagewebp($image, null, 90),
            };
            $bytes = (string) ob_get_contents();
        } finally {
            ob_end_clean();
            imagedestroy($image);
        }
        if (! $ok || $bytes === '') {
            throw ValidationException::withMessages(['receipt' => __('The receipt failed to upload.')]);
        }

        return $bytes;
    }

    /** Phone photos store rotation in EXIF, which re-encoding drops; apply it to the pixels instead. */
    private static function orient(\GdImage $image, string $path): \GdImage
    {
        $exif = function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180, 6 => -90, 8 => 90, default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);
        if ($rotated === false) {
            return $image;
        }
        imagedestroy($image);

        return $rotated;
    }

    private static function bytes(string $value): int
    {
        $number = (int) $value;

        return match (strtolower(substr(trim($value), -1))) {
            'g' => $number * 1024 ** 3, 'm' => $number * 1024 ** 2, 'k' => $number * 1024, default => $number,
        };
    }
}
