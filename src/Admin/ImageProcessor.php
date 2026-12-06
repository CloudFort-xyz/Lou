<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\LouException;
use Lou\Support\Fs;
use Lou\Support\Str;

/**
 * Validates uploaded images and re-encodes them through GD. Re-encoding strips EXIF/GPS data and any
 * payload hidden in the file. Output: WebP (or JPEG/PNG without WebP support), max width configurable.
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
     * @return array{src: string, width: int, height: int}
     */
    public function process(string $tmpFile, string $origName, string $siteDir, ?string $replacePath = null): array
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
            [$w, $h] = $this->encode($tmpFile, $siteDir . '/' . $rel, $ext === 'jpeg' ? 'jpg' : $ext);
            return ['src' => '/' . $rel, 'width' => $w, 'height' => $h];
        }
        $info = $this->check($tmpFile);
        $ext = function_exists('imagewebp') ? 'webp' : ($info[2] === IMAGETYPE_PNG ? 'png' : 'jpg');
        $rel = 'assets/uploads/' . gmdate('Y') . '/' . Str::slug(pathinfo($origName, PATHINFO_FILENAME), 'image')
            . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;
        [$w, $h] = $this->encode($tmpFile, $siteDir . '/' . $rel, $ext);
        return ['src' => '/' . $rel, 'width' => $w, 'height' => $h];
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
    private function encode(string $tmpFile, string $dest, string $ext): array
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
        $ok = match ($ext) {
            'webp' => function_exists('imagewebp') && imagewebp($img, $dest, $this->quality),
            'png'  => imagepng($img, $dest, 9),
            'gif'  => imagegif($img, $dest),
            default => imagejpeg($img, $dest, 85),
        };
        unset($img); // frees the image; imagedestroy() is a no-op since PHP 8.0 and deprecated in 8.5
        if (!$ok) {
            throw new LouException('Saving the image failed');
        }
        return [$w, $h];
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
