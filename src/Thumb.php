<?php

namespace JMultimidia\Thumb;

/**
 * Class Thumb
 *
 * High-performance on-the-fly thumbnail generator with AVIF and WebP caching.
 *
 * @package JMultimidia\Thumb
 */
class Thumb
{
    public const DEFAULT_QUALITY = 95;

    protected static string $cacheDir = '';
    protected static string $documentRoot = '';
    protected static ?string $defaultImageUrl = null;
    protected static int $defaultQuality = self::DEFAULT_QUALITY;
    protected static array $allowedDirs = [];

    /**
     * Configure global options for the thumbnail engine.
     *
     * @param array $options [
     *     'cache_dir'     => string, // Directory path where cached thumbnails will be stored
     *     'document_root' => string, // Public document root of the web application
     *     'allowed_dirs'  => array,  // Additional allowed root directories (e.g. storage path)
     *     'default_image' => string, // Fallback image URL or path when requested image does not exist
     *     'quality'       => int,    // Output image quality from 1 to 100
     * ]
     */
    public static function config(array $options): void
    {
        if (!empty($options['cache_dir'])) {
            self::$cacheDir = rtrim($options['cache_dir'], '/\\') . DIRECTORY_SEPARATOR;
        }
        if (!empty($options['document_root'])) {
            self::$documentRoot = rtrim($options['document_root'], '/\\');
        }
        if (!empty($options['allowed_dirs']) && is_array($options['allowed_dirs'])) {
            self::$allowedDirs = array_map(function ($d) {
                return rtrim($d, '/\\');
            }, $options['allowed_dirs']);
        }
        if (!empty($options['default_image'])) {
            self::$defaultImageUrl = $options['default_image'];
        }
        if (isset($options['quality'])) {
            self::$defaultQuality = (int)$options['quality'];
        }
    }

    /**
     * Get list of allowed root directories for security path checks.
     */
    public static function getAllowedRoots(): array
    {
        $roots = [];
        $docRoot = self::getDocumentRoot();
        if (!empty($docRoot)) {
            $roots[] = $docRoot;
            $parent = dirname($docRoot);
            if (!empty($parent) && $parent !== $docRoot) {
                $roots[] = $parent;
            }
        }
        foreach (self::$allowedDirs as $dir) {
            if (!empty($dir)) {
                $roots[] = $dir;
            }
        }
        return array_values(array_unique($roots));
    }

    /**
     * Get the configured cache directory, creating it if it doesn't exist.
     */
    public static function getCacheDir(): string
    {
        if (empty(self::$cacheDir)) {
            $root = self::getDocumentRoot();
            self::$cacheDir = dirname($root) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR;
        }

        if (!is_dir(self::$cacheDir)) {
            @mkdir(self::$cacheDir, 0755, true);
        }

        return self::$cacheDir;
    }

    /**
     * Get the configured document root or detect automatically from $_SERVER.
     */
    public static function getDocumentRoot(): string
    {
        if (empty(self::$documentRoot)) {
            self::$documentRoot = defined('DOCUMENT_ROOT') ? DOCUMENT_ROOT : ($_SERVER['DOCUMENT_ROOT'] ?? getcwd());
        }
        return self::$documentRoot;
    }

    /**
     * Process, cache, and serve the requested thumbnail.
     *
     * @param string|null $imagePath Relative path or remote URL of the image
     * @param int|null $width Target width in pixels
     * @param int|null $height Target height in pixels
     * @param int|null $quality Image quality (1-100)
     * @param bool $nocache Force bypass of cache
     */
    public static function serve(?string $imagePath = null, ?int $width = null, ?int $height = null, ?int $quality = null, bool $nocache = false): void
    {
        $cacheDir = self::getCacheDir();

        if (!is_dir($cacheDir) || !is_readable($cacheDir)) {
            header('HTTP/1.1 500 Internal Server Error');
            echo 'Error: Cache directory is not readable';
            exit();
        }

        $imagePath = $imagePath ?? ($_GET['image'] ?? null);
        $w = $width ?? (isset($_GET['w']) ? (int)$_GET['w'] : (isset($_GET['width']) ? (int)$_GET['width'] : null));
        $h = $height ?? (isset($_GET['h']) ? (int)$_GET['h'] : (isset($_GET['height']) ? (int)$_GET['height'] : null));
        $quality = $quality ?? (isset($_GET['quality']) ? (int)$_GET['quality'] : self::$defaultQuality);
        $nocache = $nocache || isset($_GET['nocache']);

        if (!$imagePath || !$w || !$h) {
            header('HTTP/1.1 400 Bad Request');
            echo 'Error: Image, width, and height parameters are required';
            exit();
        }

        $image = self::resolveImagePath((string)$imagePath, $cacheDir);

        if (!$image || !file_exists($image)) {
            $default = self::$defaultImageUrl ?? (defined('DEFAULT_IMAGE_URL') ? DEFAULT_IMAGE_URL : null);
            if ($default) {
                header('Location: ' . $default);
                exit();
            }
            header('HTTP/1.1 404 Not Found');
            echo 'Error: Image not found';
            exit();
        }

        $real_image = realpath($image);
        if ($real_image === false) {
            header('HTTP/1.1 400 Bad Request');
            echo 'Error: Malformed image path.';
            exit();
        }

        $normalized_real_image = str_replace('\\', '/', $real_image);
        $isWin = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN');
        if ($isWin) {
            $normalized_real_image = strtolower($normalized_real_image);
        }

        $isAllowed = false;
        foreach (self::getAllowedRoots() as $allowedRoot) {
            $real_root = realpath($allowedRoot);
            if ($real_root) {
                $normalized_root = str_replace('\\', '/', $real_root);
                if ($isWin) {
                    $normalized_root = strtolower($normalized_root);
                }
                $normalized_root = rtrim($normalized_root, '/');
                if (strpos($normalized_real_image, $normalized_root . '/') === 0 || $normalized_real_image === $normalized_root) {
                    $isAllowed = true;
                    break;
                }
            }
        }

        // Security check: ensure image stays inside allowed roots
        if (!$isAllowed) {
            header('HTTP/1.1 400 Bad Request');
            echo 'Error: Malformed image path. Image is outside document root.';
            exit();
        }

        $size = @getimagesize($image);
        if (!$size || substr($size['mime'], 0, 6) !== 'image/') {
            header('HTTP/1.1 400 Bad Request');
            echo 'Error: Requested file is not a supported image type: ' . htmlspecialchars($image, ENT_QUOTES, 'UTF-8');
            exit();
        }

        $originalWidth = $size[0];
        $originalHeight = $size[1];
        $mime = $size['mime'];

        $supportsAvif = function_exists('imageavif');
        $outputExt = $supportsAvif ? '.avif' : '.webp';
        $outputMime = $supportsAvif ? 'image/avif' : 'image/webp';
        $imageOutputFunction = $supportsAvif ? 'imageavif' : 'imagewebp';
        $downloadName = pathinfo($image, PATHINFO_FILENAME) . $outputExt;

        $thumbHash = md5($image . $w . $h . $quality . $outputExt);
        $thumbPath = $cacheDir . $thumbHash . $outputExt;

        // Serve cached version if still fresh
        if (!$nocache && file_exists($thumbPath)) {
            $imageModified = filemtime($image);
            $thumbModified = filemtime($thumbPath);
            if ($imageModified < $thumbModified) {
                $data = file_get_contents($thumbPath);
                self::handleBrowserCache(md5($data), gmdate('D, d M Y H:i:s', $thumbModified) . ' GMT');
                header("Content-Type: " . $outputMime);
                header('Content-Length: ' . strlen($data));
                header("Cache-Control: public, max-age=31536000, immutable");
                header('Content-Disposition: inline; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
                echo $data;
                exit();
            }
        }

        $saveAlphaChannel = false;
        $imageCreationFunction = 'imagecreatefromjpeg';
        $dst = imagecreatetruecolor($w, $h);

        switch ($mime) {
            case 'image/gif':
                $imageCreationFunction = 'imagecreatefromgif';
                $saveAlphaChannel = true;
                break;
            case 'image/png':
                $imageCreationFunction = 'imagecreatefrompng';
                $saveAlphaChannel = true;
                break;
            case 'image/jpeg':
                $imageCreationFunction = 'imagecreatefromjpeg';
                break;
            case 'image/webp':
                $imageCreationFunction = 'imagecreatefromwebp';
                $saveAlphaChannel = true;
                break;
            case 'image/avif':
                if (function_exists('imagecreatefromavif')) {
                    $imageCreationFunction = 'imagecreatefromavif';
                    $saveAlphaChannel = true;
                    break;
                }
                header("Content-Type: $mime");
                header('Content-Length: ' . filesize($image));
                header('Content-Disposition: inline; filename="' . basename($image) . '"');
                readfile($image);
                exit();
            default:
                break;
        }

        $src = @$imageCreationFunction($image);
        if (!$src) {
            header('HTTP/1.1 500 Internal Server Error');
            echo 'Error: Failed to create image resource from source';
            exit();
        }

        if ($saveAlphaChannel) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
        }

        $ratio = $originalWidth / $originalHeight;
        if ($w / $h <= $ratio) {
            $resizeWidth = $h * $ratio;
            $resizeHeight = $h;
        } else {
            $resizeWidth = $w;
            $resizeHeight = $w / $ratio;
        }

        imagecopyresampled($dst, $src, 0, 0, 0, 0, (int)$resizeWidth, (int)$resizeHeight, $originalWidth, $originalHeight);

        // Write output to cache file
        $imageOutputFunction($dst, $thumbPath, $quality);

        ob_start();
        $imageOutputFunction($dst, null, $quality);
        $data = ob_get_contents();
        ob_end_clean();

        // imagedestroy() é deprecated no PHP 8.5 (e sem efeito desde o 8.0):
        // os recursos GD são liberados sozinhos, então não há o que destruir.

        if ($nocache && file_exists($image)) {
            @unlink($image);
        }

        self::handleBrowserCache(md5($data), gmdate('D, d M Y H:i:s', filemtime($thumbPath)) . ' GMT');
        header("Content-Type: " . $outputMime);
        header('Content-Length: ' . strlen($data));
        header("Cache-Control: public, max-age=31536000, immutable");
        header('Content-Disposition: inline; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
        echo $data;
        exit();
    }

    /**
     * Resolve local image file path or download remote URL to temporary cache.
     */
    protected static function resolveImagePath(string $image, string $cacheDir): string
    {
        if (!filter_var($image, FILTER_VALIDATE_URL)) {
            $cleaned = ltrim($image, '/');
            $docPath = self::getDocumentRoot() . '/' . $cleaned;
            if (file_exists($docPath)) {
                return $docPath;
            }
            $parentPath = dirname(self::getDocumentRoot()) . '/' . $cleaned;
            if (file_exists($parentPath)) {
                return $parentPath;
            }
            return $docPath;
        }

        $ext = pathinfo(preg_replace('/^(s?f|ht)tps?:\/\/[^\/]+/i', '', $image), PATHINFO_EXTENSION);
        $tmpImagePath = $cacheDir . md5($image);
        if ($ext) {
            $tmpImagePath .= '.' . $ext;
        }

        if (!file_exists($tmpImagePath)) {
            $imageContent = @file_get_contents($image);
            if (!$imageContent) {
                header('HTTP/1.1 400 Bad Request');
                echo 'Error: Unable to download remote image';
                exit();
            }
            file_put_contents($tmpImagePath, $imageContent);
        }

        return $tmpImagePath;
    }

    /**
     * Handle browser conditional HTTP validation (304 Not Modified, ETag, Last-Modified).
     */
    protected static function handleBrowserCache(string $tag, string $lastModified): void
    {
        header("Last-Modified: $lastModified");
        header("ETag: \"{$tag}\"");

        $ifNoneMatch = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? stripslashes($_SERVER['HTTP_IF_NONE_MATCH']) : false;
        $ifModifiedSince = isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? stripslashes($_SERVER['HTTP_IF_MODIFIED_SINCE']) : false;

        if (!$ifNoneMatch && !$ifModifiedSince) {
            return;
        }

        if ($ifNoneMatch && $ifNoneMatch != $tag && $ifNoneMatch != '"' . $tag . '"') {
            return;
        }

        if ($ifModifiedSince && $ifModifiedSince != $lastModified) {
            return;
        }

        header('HTTP/1.1 304 Not Modified');
        exit();
    }
}
