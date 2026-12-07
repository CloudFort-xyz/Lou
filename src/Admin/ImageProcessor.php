<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\LouException;
use Lou\Support\Fs;
use Lou\Support\Str;

/**
 * Validates uploaded images and re-encodes them through GD. Re-encoding strips EXIF/GPS data and any
 * payload hidden in the file. Output: WebP (or JPEG/PNG without WebP support), max width configurable.
 *
 * An optional crop (see crop()) cuts the image before it is scaled, so it is encoded only once.
 */
final class ImageProcessor
{
    private const MAX_BYTES = 15 * 1024 * 1024;
    private const MAX_PIXELS = 40_000_000;

    public function __construct(private readonly int $maxWidth = 1920, private readonly int $quality = 82)
    {
        if (!extension_loaded('gd')) {
            throw new LouException('The PHP gd extension is required for image uploads');
        }
    }

    /**
     * @param string $tmpFile  the uploaded file
     * @param string $origName the client's file name (only used for the slug)
     * @param string $siteDir  site/ directory; files go to site/assets/uploads/YYYY/
     * @param string|null $replacePath an existing image under /assets/ (an upload or a theme image) to overwrite in place: the new image is
     *                                 saved in that file's format, so its address stays the same
     * @param array{0: float, 1: float, 2: float, 3: float}|null $crop the part to keep, from crop()
     * @return array{src: string, width: int, height: int}
     */
    public function process(string $tmpFile, string $origName, string $siteDir, ?string $replacePath = null, ?array $crop = null): array
    {
        if ($replacePath !== null) {
            $ext = strtolower(pathinfo($replacePath, PATHINFO_EXTENSION));
            // uploads, and the theme's own images (Media → Theme images), which keep their address too
            $theme = (bool) preg_match('#^/assets/[A-Za-z0-9._/-]+$#', $replacePath) && !str_contains($replacePath, '..') && !str_contains($replacePath, '//');
            if (!(FileUpload::replaceable($replacePath) || $theme)) {
                throw new LouException('Only images in the site files can be replaced');
            }
            if (!in_array($ext, ['webp', 'png', 'jpg', 'jpeg', 'gif'], true)) {
                throw new LouException('Only JPEG, PNG, GIF and WebP images can be replaced');
            }
            $rel = ltrim($replacePath, '/');
            [$w, $h] = $this->encode($tmpFile, $siteDir . '/' . $rel, $ext === 'jpeg' ? 'jpg' : $ext, $crop);
            return ['src' => '/' . $rel, 'width' => $w, 'height' => $h];
        }
        $info = $this->check($tmpFile);
        $ext = function_exists('imagewebp') ? 'webp' : ($info[2] === IMAGETYPE_PNG ? 'png' : 'jpg');
        $rel = 'assets/uploads/' . gmdate('Y') . '/' . Str::slug(pathinfo($origName, PATHINFO_FILENAME), 'image')
            . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;
        [$w, $h] = $this->encode($tmpFile, $siteDir . '/' . $rel, $ext, $crop);
        return ['src' => '/' . $rel, 'width' => $w, 'height' => $h];
    }

    /**
     * The crop a form sent ("x,y,w,h": the left and top edge, width and height of the part to keep, each a fraction of the
     * image's width or height, after EXIF rotation, as the browser shows it). Fractions keep it independent of the size the
     * crop box showed the picture at. '' means no crop; anything else that isn't a sensible rectangle is refused.
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    public static function crop(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $n = '(0|1|0?\.\d{1,8}|1\.0{1,8})';
        if (!preg_match("/^$n,$n,$n,$n$/", $raw)) {
            throw new LouException('The crop could not be read');
        }
        [$x, $y, $w, $h] = array_map('floatval', explode(',', $raw));
        if ($w < 0.01 || $h < 0.01 || $x + $w > 1.0001 || $y + $h > 1.0001) {
            throw new LouException('The crop could not be read');
        }
        // the whole picture: nothing to cut
        return $x === 0.0 && $y === 0.0 && $w >= 0.9999 && $h >= 0.9999 ? null : [$x, $y, $w, $h];
    }

    /**
     * Re-encodes an image to $dest (any path, such as a cache file) as WebP when GD can, else PNG or JPEG.
     * @return array{file: string, width: int, height: int} file: the name written ($destWithoutExt + extension)
     */
    public function processTo(string $tmpFile, string $destWithoutExt): array
    {
        $info = $this->check($tmpFile);
        $ext = function_exists('imagewebp') ? 'webp' : ($info[2] === IMAGETYPE_PNG ? 'png' : 'jpg');
        [$w, $h] = $this->encode($tmpFile, "$destWithoutExt.$ext", $ext);
        return ['file' => basename("$destWithoutExt.$ext"), 'width' => $w, 'height' => $h];
    }

    /** @return array<int|string, mixed> getimagesize() of an image that may be processed */
    private function check(string $tmpFile): array
    {
        if (!is_file($tmpFile) || filesize($tmpFile) === 0) {
            throw new LouException('Upload failed');
        }
        if (filesize($tmpFile) > self::MAX_BYTES) {
            throw new LouException('Image is too large (max 15 MB)');
        }
        $info = @getimagesize($tmpFile);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new LouException('Only JPEG, PNG, GIF and WebP images are allowed');
        }
        [$w, $h] = $info;
        if ($w * $h > self::MAX_PIXELS) {
            throw new LouException('Image dimensions are too large');
        }
        return $info;
    }

    /** @return array{0: int, 1: int} width and height written */
    private function encode(string $tmpFile, string $dest, string $ext, ?array $crop = null): array
    {
        $info = $this->check($tmpFile);
        $img = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($tmpFile),
            IMAGETYPE_PNG  => @imagecreatefrompng($tmpFile),
            IMAGETYPE_GIF  => @imagecreatefromgif($tmpFile),
            IMAGETYPE_WEBP => @imagecreatefromwebp($tmpFile),
        };
        if (!$img) {
            throw new LouException('The image could not be read');
        }
        if ($info[2] === IMAGETYPE_JPEG) {
            $img = $this->orient($img, $tmpFile);
        }
        if (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }
        imagealphablending($img, false);
        imagesavealpha($img, true);

        if ($crop !== null) {
            $img = $this->cut($img, $crop);
        }
        if (imagesx($img) > $this->maxWidth) {
            $scaled = imagescale($img, $this->maxWidth, -1, IMG_BICUBIC);
            if ($scaled) {
                $img = $scaled;
                imagealphablending($img, false);
                imagesavealpha($img, true);
            }
        }
        $w = imagesx($img);
        $h = imagesy($img);

        Fs::ensureDir(dirname($dest));
        // into a temp file first, which then replaces $dest: a replaced image may be a hard link that a preview,
        // a build or another draft still shares (Fs::copyFile()), and those must keep the old picture
        $tmp = dirname($dest) . '/.' . basename($dest) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $ok = match ($ext) {
            'webp' => function_exists('imagewebp') && imagewebp($img, $tmp, $this->quality),
            'png'  => imagepng($img, $tmp, 9),
            'gif'  => imagegif($img, $tmp),
            default => imagejpeg($img, $tmp, 85),
        };
        unset($img); // frees the image; imagedestroy() is a no-op since PHP 8.0 and deprecated in 8.5
        if (!$ok) {
            @unlink($tmp);
            throw new LouException('Saving the image failed');
        }
        try {
            Fs::moveInto($tmp, $dest);
        } catch (LouException) {
            @unlink($tmp);
            throw new LouException('Saving the image failed');
        }
        return [$w, $h];
    }

    /** @param array{0: float, 1: float, 2: float, 3: float} $crop */
    private function cut(\GdImage $img, array $crop): \GdImage
    {
        $iw = imagesx($img);
        $ih = imagesy($img);
        $x = min($iw - 1, max(0, (int) round($crop[0] * $iw)));
        $y = min($ih - 1, max(0, (int) round($crop[1] * $ih)));
        $w = min($iw - $x, max(1, (int) round($crop[2] * $iw)));
        $h = min($ih - $y, max(1, (int) round($crop[3] * $ih)));
        // imagecopy() onto a transparent canvas, so a PNG's or WebP's transparency survives the cut
        $cut = imagecreatetruecolor($w, $h);
        imagealphablending($cut, false);
        imagesavealpha($cut, true);
        imagefill($cut, 0, 0, (int) imagecolorallocatealpha($cut, 0, 0, 0, 127));
        imagecopy($cut, $img, 0, 0, $x, $y, $w, $h);
        return $cut;
    }

    private function orient(\GdImage $img, string $file): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $img;
        }
        $o = (int) (@exif_read_data($file)['Orientation'] ?? 1);
        $rotated = match ($o) {
            3       => imagerotate($img, 180, 0),
            6       => imagerotate($img, -90, 0),
            8       => imagerotate($img, 90, 0),
            default => null,
        };
        return $rotated ?: $img;
    }
}
