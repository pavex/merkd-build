<?php

/**
 * Converts a source image to multiple sized variants using Nette\Utils\Image.
 *
 * Returns an ImageResult with processing metadata — the caller is responsible
 * for assembling and persisting the AssetDataset.
 *
 * @author    pavex@ines.cz
 * @copyright 2026 Pavel Macháček
 * @license   MIT
 * @package   Merkd\Builder\Image
 */

namespace Merkd\Builder\Image;

use Nette\Utils\FileSystem;
use Nette\Utils\Image;
use Nette\Utils\ImageColor;
use Nette\Utils\ImageType;


final class ImageProcessor
{

    const DEFAULT_JPG_QUALITY = 85;
    const DEFAULT_AVIF_QUALITY = 60;
    const DEFAULT_SIZES = [400, 800, 1600];

    // Hard cap independent of memory_limit — GD decode time/CPU cost grows with
    // pixel count regardless of how much RAM is available, so this also guards
    // against pathologically large images even on a memory_limit=-1 setup.
    const DEFAULT_MAX_MEGAPIXELS = 80.0;

    // Optional additional hard cap on estimated decode memory in MB, independent
    // of both max_megapixels and the script's memory_limit. 0 = disabled (default).
    const DEFAULT_MAX_MEMORY_MB = 0.0;

    // Reserve kept free after the estimated decode allocation, so the rest of the
    // request/script has room to run (saving files, logging, etc.) without hitting
    // "Allowed memory size exhausted".
    const MEMORY_RESERVE_BYTES = 16 * 1024 * 1024;

    public string $output_dir;
    public string $public_path = '/';
    public int $jpg_quality = self::DEFAULT_JPG_QUALITY;
    public int $avif_quality = self::DEFAULT_AVIF_QUALITY;
    public array $sizes = self::DEFAULT_SIZES;
    public float $max_megapixels = self::DEFAULT_MAX_MEGAPIXELS;
    public float $max_memory_mb = self::DEFAULT_MAX_MEMORY_MB;


    /**
     * Processes a single image file — converts and saves multiple sizes in JPG + AVIF.
     *
     * For each entry in $sizes a pair of files is written:
     *   {slug}_{width}px.jpg / {slug}_{width}px.avif
     *
     * Additionally a default fallback is saved at max($sizes):
     *   {slug}.jpg / {slug}.avif
     *
     * Image::ShrinkOnly ensures images smaller than a target width are not upscaled.
     *
     * @param callable|null $log function(string $message): void
     */
    public function process(string $file_path, string $sub_dir = '', ?callable $log = null): ?ImageResult
    {
        if (!is_file($file_path) || !is_readable($file_path)) {
            return null;
        }

        $memoryError = $this->checkMemoryBudget($file_path);
        if ($memoryError !== null) {
            if ($log) {
                $log('-> error: ' . basename($file_path) . ' (' . $memoryError . ')');
            }
            return null;
        }

        try {
            $type = null;
            $sourceImage = Image::fromFile($file_path, $type);
        }
        catch (\Throwable) {
            return null;
        }

        // Force truecolor. Palette/indexed source images (e.g. PNG color type 3) would
        // otherwise stay palette-mode whenever a ShrinkOnly resize is a no-op (target
        // size >= source size) — and GD's imageavif() silently writes a 0-byte file for
        // palette images while still reporting success (returns true either way).
        if (!$sourceImage->isTrueColor()) {
            $sourceImage->paletteToTrueColor();
        }

        $slug = pathinfo($file_path, PATHINFO_FILENAME);
        $hash = (int) hexdec(hash_file('crc32b', $file_path));
        $mimeType = Image::typeToMimeType($type);
        $origW = $sourceImage->getWidth();
        $origH = $sourceImage->getHeight();
        $avifSupported = Image::isTypeSupported(ImageType::AVIF);

        $targetDir = rtrim(FileSystem::unixSlashes($this->output_dir), '/');
        $targetPublic = trim(FileSystem::unixSlashes($this->public_path), '/');
        $targetPublic = $targetPublic === '' ? '/' : '/' . $targetPublic . '/';

        if ($sub_dir !== '' && $sub_dir !== '.') {
            $subDir = FileSystem::unixSlashes($sub_dir);
            $targetDir = FileSystem::joinPaths($targetDir, $subDir);
            $targetPublic .= trim($subDir, '/') . '/';
        }

        FileSystem::createDir($targetDir);

        $variants = [];
        $generatedSizes = [];

        foreach ($this->sizes as $width) {
            $resized = clone $sourceImage;
            $resized->resize($width, null, Image::ShrinkOnly);
            $basePath = FileSystem::joinPaths($targetDir, "{$slug}_{$width}px");

            $savedJpg = $this->saveJpg($resized, "{$basePath}.jpg");
            $savedAvif = $avifSupported && $this->saveAvif($resized, "{$basePath}.avif");

            if ($log) {
                $log("   {$slug}_{$width}px.jpg  " . ($savedJpg ? 'OK' : 'ERROR'));
                $log("   {$slug}_{$width}px.avif " . ($savedAvif ? 'OK' : 'skip'));
            }

            if ($savedJpg && !in_array('jpg', $variants, true)) $variants[] = 'jpg';
            if ($savedAvif && !in_array('avif', $variants, true)) $variants[] = 'avif';
            $generatedSizes[] = $width;
        }

        $default = clone $sourceImage;
        $default->resize(max($this->sizes), null, Image::ShrinkOnly);
        $defaultBase = FileSystem::joinPaths($targetDir, $slug);

        $savedJpg = $this->saveJpg($default, "{$defaultBase}.jpg");
        $savedAvif = $avifSupported && $this->saveAvif($default, "{$defaultBase}.avif");

        if ($log) {
            $log("   {$slug}.jpg  " . ($savedJpg ? 'OK' : 'ERROR') . '  (default)');
            $log("   {$slug}.avif " . ($savedAvif ? 'OK' : 'skip') . '  (default)');
        }

        if ($savedJpg && !in_array('jpg', $variants, true)) $variants[] = 'jpg';
        if ($savedAvif && !in_array('avif', $variants, true)) $variants[] = 'avif';

        $result = new ImageResult();
        $result->relative_url = '';
        $result->public_path = $targetPublic;
        $result->mime_type = $mimeType;
        $result->width = $origW;
        $result->height = $origH;
        $result->hash = $hash;
        $result->variants = $variants;
        $result->sizes = $generatedSizes;

        return $result;
    }


    /**
     * Estimates GD's decode memory footprint from the image dimensions (via getimagesize(),
     * without loading the full bitmap into memory) and compares it against the memory
     * actually available to this script right now. Returns null when the budget looks
     * fine, or a human-readable reason when the image should be skipped instead of
     * risking a fatal "Allowed memory size exhausted" that would take down the whole build.
     *
     * Three independent layers, all must pass:
     *   - max_megapixels: a hard cap independent of memory_limit. Decoding cost (CPU/time)
     *     scales with pixel count regardless of how much RAM is configured, so this also
     *     protects a memory_limit=-1 (unlimited) setup against pathological input.
     *   - max_memory_mb: an optional hard cap on estimated decode memory in MB, independent
     *     of both max_megapixels and memory_limit. Disabled by default (0) — useful when
     *     an operator wants a fixed ceiling regardless of what memory_limit happens to be.
     *   - a dynamic check against the actual memory_limit/memory_get_usage() of this run,
     *     since two large images processed back-to-back in the same script can exhaust
     *     memory even if each one individually would be under the hard caps above.
     *
     * Note: GD always decodes to 4 bytes/pixel (32-bit RGBA) internally regardless of the
     * source file's real bit depth/channel count, so those getimagesize() fields are
     * deliberately not used here — they would under-estimate for e.g. 8-bit palette PNGs.
     */
    private function checkMemoryBudget(string $file_path): ?string
    {
        $info = @getimagesize($file_path);
        if ($info === false || $info[0] <= 0 || $info[1] <= 0) {
            return null; // Not our concern — Image::fromFile() will report the real error.
        }

        [$width, $height] = $info;

        $megapixels = ($width * $height) / 1_000_000;
        if ($megapixels > $this->max_megapixels) {
            return sprintf(
                '%dx%d px (%.1f Mpx) exceeds max_megapixels limit of %.1f Mpx',
                $width, $height, $megapixels, $this->max_megapixels
            );
        }

        $estimatedBytes = (int) ceil($width * $height * 4 * 1.65);

        if ($this->max_memory_mb > 0) {
            $capBytes = (int) ($this->max_memory_mb * 1024 * 1024);
            if ($estimatedBytes > $capBytes) {
                return sprintf(
                    '%dx%d px needs ~%.1f MB to decode, exceeds max_memory_mb limit of %.1f MB',
                    $width, $height, $estimatedBytes / 1048576, $this->max_memory_mb
                );
            }
        }

        $memoryLimit = self::parseMemoryLimit((string) ini_get('memory_limit'));
        if ($memoryLimit === -1) {
            return null; // Unlimited memory_limit.
        }

        $available = $memoryLimit - memory_get_usage(true) - self::MEMORY_RESERVE_BYTES;

        if ($estimatedBytes > $available) {
            return sprintf(
                '%dx%d px needs ~%.1f MB to decode, only ~%.1f MB available (memory_limit=%s)',
                $width, $height, $estimatedBytes / 1048576, max(0, $available) / 1048576, (string) ini_get('memory_limit')
            );
        }

        return null;
    }


    /** Converts a php.ini memory_limit value (e.g. "128M", "-1", "1073741824") to bytes. */
    private static function parseMemoryLimit(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }

        $unit = strtoupper(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'G' => $number * 1024 * 1024 * 1024,
            'M' => $number * 1024 * 1024,
            'K' => $number * 1024,
            default => $number,
        };
    }


    private function saveJpg(Image $image, string $path): bool
    {
        try {
            $flat = Image::fromBlank($image->getWidth(), $image->getHeight(), ImageColor::rgb(255, 255, 255));
            $flat->place($image, 0, 0);
            $flat->save($path, $this->jpg_quality, ImageType::JPEG);
            return $this->verifyOutput($path);
        }
        catch (\Throwable) {
            return false;
        }
    }


    private function saveAvif(Image $image, string $path): bool
    {
        try {
            $image->save($path, $this->avif_quality, ImageType::AVIF);
            return $this->verifyOutput($path);
        }
        catch (\Throwable) {
            return false;
        }
    }


    /**
     * Confirms the saved file actually contains data.
     *
     * GD's save functions (imageavif() in particular) can return true / raise no
     * exception while writing an empty or truncated file. Treat a 0-byte result as a
     * failure and remove it, so it can't linger as a broken asset on disk or in srcset.
     */
    private function verifyOutput(string $path): bool
    {
        if (is_file($path) && filesize($path) > 0) {
            return true;
        }

        if (is_file($path)) {
            @unlink($path);
        }

        return false;
    }


}
