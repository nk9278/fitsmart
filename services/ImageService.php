<?php
declare(strict_types=1);

/**
 * Validates uploads by content (not extension), re-encodes to JPEG (drops EXIF/GPS),
 * resizes to max 1024px and makes a 300px thumbnail. Files live in storage/ (outside docroot).
 */
final class ImageService
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** @return array{path: string, thumb: string} relative to storage/ */
    public static function store(array $file, string $folder, int $max = 1024, bool $thumb = true): array
    {
        if ($file['size'] > self::MAX_BYTES) {
            throw ApiException::validation(['photo' => 'Photo is too large (max 8 MB).']);
        }
        $info = @getimagesize($file['tmp_name']);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ApiException::validation(['photo' => 'Please upload a JPG, PNG or WebP photo.']);
        }
        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file['tmp_name']),
            IMAGETYPE_PNG  => @imagecreatefrompng($file['tmp_name']),
            IMAGETYPE_WEBP => @imagecreatefromwebp($file['tmp_name']),
        };
        if (!$src) {
            throw ApiException::validation(['photo' => 'This photo could not be read.']);
        }
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file['tmp_name']);
            $src = self::orient($src, (int) ($exif['Orientation'] ?? 1));
        }

        $sub = $folder . '/' . date('Y/m');
        $dir = STORAGE_PATH . '/' . $sub;
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create storage folder');
        }
        $name = random_token(12);
        $main = "$sub/$name.jpg";
        self::saveResized($src, STORAGE_PATH . '/' . $main, $max, 75);
        $th = '';
        if ($thumb) {
            $th = "$sub/{$name}_t.jpg";
            self::saveResized($src, STORAGE_PATH . '/' . $th, 300, 70);
        }
        imagedestroy($src);
        return ['path' => $main, 'thumb' => $th];
    }

    private static function saveResized(GdImage $src, string $dest, int $max, int $quality): void
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, $max / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagejpeg($dst, $dest, $quality);
        imagedestroy($dst);
    }

    private static function orient(GdImage $img, int $o): GdImage
    {
        return match ($o) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => $img,
        };
    }

    /** Signed media URL, valid for $ttl seconds, stable within the window so app caching works. */
    public static function url(?string $relPath, int $ttl = 604800): ?string
    {
        if (!$relPath) {
            return null;
        }
        $exp = (int) (ceil(time() / $ttl) * $ttl) + $ttl;
        $sig = hash_hmac('sha256', $relPath . '|' . $exp, (string) Env::get('APP_KEY', 'fitsmart'));
        return app_url('media.php') . '?p=' . rawurlencode($relPath) . '&e=' . $exp . '&s=' . substr($sig, 0, 32);
    }

    public static function verify(string $relPath, int $exp, string $sig): bool
    {
        if ($exp < time() || str_contains($relPath, '..')) {
            return false;
        }
        $expected = substr(hash_hmac('sha256', $relPath . '|' . $exp, (string) Env::get('APP_KEY', 'fitsmart')), 0, 32);
        return hash_equals($expected, $sig);
    }

    public static function delete(?string $relPath): void
    {
        if ($relPath && !str_contains($relPath, '..')) {
            @unlink(STORAGE_PATH . '/' . $relPath);
        }
    }
}
