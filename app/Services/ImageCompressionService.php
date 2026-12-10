<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;

class ImageCompressionService
{
    public const MAX_UNDER_30KB = 30720;

    /**
     * Store an uploaded image under $destDir strictly <= $maxBytes (30 KB by default),
     * applying optional crop coordinates and iterative WebP/JPEG downscaling via GD.
     *
     * @param  array{x: float, y: float, w: float, h: float}|null  $cropRect
     * @return array{path: string, filename: string, size_bytes: int, width: int|null, height: int|null}
     */
    public function storeUnderLimit(
        UploadedFile $file,
        string $destDir,
        string $baseName,
        int $maxBytes = self::MAX_UNDER_30KB,
        ?array $cropRect = null
    ): array {
        if (! is_dir($destDir)) {
            mkdir($destDir, 0755, true);
        }

        $hasCrop = $cropRect !== null && ($cropRect['w'] ?? 0) > 0 && ($cropRect['h'] ?? 0) > 0;
        $origSize = (int) ($file->getSize() ?: 0);
        $origExt = strtolower($file->getClientOriginalExtension() ?: '');

        // Fast-path: already cropped/compressed in browser under the byte limit.
        if (! $hasCrop && $origSize > 0 && $origSize <= $maxBytes && in_array($origExt, ['webp', 'jpg', 'jpeg', 'png'], true)) {
            $filename = $baseName.'.'.$origExt;
            $file->move($destDir, $filename);
            $savedPath = rtrim($destDir, '/\\').DIRECTORY_SEPARATOR.$filename;
            $info = @getimagesize($savedPath);

            return [
                'path' => $savedPath,
                'filename' => $filename,
                'size_bytes' => (int) (filesize($savedPath) ?: $origSize),
                'width' => $info[0] ?? null,
                'height' => $info[1] ?? null,
            ];
        }

        $saved = $this->cropAndCompressFile(
            (string) $file->getRealPath(),
            rtrim($destDir, '/\\').DIRECTORY_SEPARATOR.$baseName,
            $maxBytes,
            $hasCrop ? $cropRect : null
        );

        return [
            'path' => $saved['path'],
            'filename' => basename($saved['path']),
            'size_bytes' => $saved['size_bytes'],
            'width' => $saved['width'],
            'height' => $saved['height'],
        ];
    }

    /**
     * Crop and iteratively downscale/compress an image via GD until <= $maxBytes.
     *
     * @param  array{x: float, y: float, w: float, h: float}|null  $cropRect
     * @return array{path: string, size_bytes: int, width: int, height: int}
     */
    public function cropAndCompressFile(string $sourcePath, string $destBasePath, int $maxBytes, ?array $cropRect): array
    {
        $raw = @file_get_contents($sourcePath);
        if ($raw === false) {
            throw new \RuntimeException('Could not read uploaded image file.');
        }

        $src = @imagecreatefromstring($raw);
        if (! $src) {
            throw new \RuntimeException('Unsupported or corrupted image file.');
        }

        try {
            $srcW = imagesx($src);
            $srcH = imagesy($src);

            $sx = $cropRect ? max(0, min($srcW - 1, (int) round($cropRect['x']))) : 0;
            $sy = $cropRect ? max(0, min($srcH - 1, (int) round($cropRect['y']))) : 0;
            $sw = $cropRect ? max(1, min($srcW - $sx, (int) round($cropRect['w']))) : $srcW;
            $sh = $cropRect ? max(1, min($srcH - $sy, (int) round($cropRect['h']))) : $srcH;

            $useWebp = function_exists('imagewebp');
            $ext = $useWebp ? 'webp' : 'jpg';
            $destPath = $destBasePath.'.'.$ext;

            foreach ([480, 380, 320, 260, 200, 160] as $maxWidth) {
                $targetW = min($maxWidth, $sw);
                $targetH = max(1, (int) round($targetW * ($sh / $sw)));

                $canvas = imagecreatetruecolor($targetW, $targetH);
                $white = imagecolorallocate($canvas, 255, 255, 255);
                imagefill($canvas, 0, 0, $white);
                imagecopyresampled($canvas, $src, 0, 0, $sx, $sy, $targetW, $targetH, $sw, $sh);

                foreach ([82, 70, 58, 46, 34, 24, 15] as $quality) {
                    if ($useWebp) {
                        imagewebp($canvas, $destPath, $quality);
                    } else {
                        imagejpeg($canvas, $destPath, $quality);
                    }
                    clearstatcache(true, $destPath);
                    $size = @filesize($destPath);
                    if ($size !== false && $size <= $maxBytes) {
                        imagedestroy($canvas);

                        return [
                            'path' => $destPath,
                            'size_bytes' => $size,
                            'width' => $targetW,
                            'height' => $targetH,
                        ];
                    }
                }

                imagedestroy($canvas);
            }

            clearstatcache(true, $destPath);
            $finalSize = (int) (@filesize($destPath) ?: 0);
            if ($finalSize > 0 && $finalSize <= $maxBytes) {
                return [
                    'path' => $destPath,
                    'size_bytes' => $finalSize,
                    'width' => 160,
                    'height' => max(1, (int) round(160 * ($sh / $sw))),
                ];
            }

            @unlink($destPath);
            throw new \RuntimeException('Could not compress image under 30 KB cleanly.');
        } finally {
            imagedestroy($src);
        }
    }
}
