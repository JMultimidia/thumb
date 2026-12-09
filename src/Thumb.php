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

    /** Versão do algoritmo de geração; mudar invalida o cache em disco. */
    public const CACHE_VERSION = 'smart-crop-2';

    protected static string $cacheDir = '';
    protected static string $documentRoot = '';
    protected static ?string $defaultImageUrl = null;
    protected static int $defaultQuality = self::DEFAULT_QUALITY;
    protected static array $allowedDirs = [];

    /** Corte inteligente (mantém o rosto na área visível). */
    protected static bool $smartCrop = true;

    /** Tempo de cache no navegador, em segundos (default: 1 ano). */
    protected static int $cacheMaxAge = 31536000;

    /** Onde ancorar o corte quando não há rosto: center, top, bottom. */
    protected static string $cropFocus = 'center';

    /** Como gerar AVIF: auto (GD, senão cavif), gd, cli ou off (sempre WebP). */
    protected static string $avifEncoder = 'auto';

    /** Binário do cavif (busca no PATH quando não é caminho absoluto). */
    protected static string $avifCliPath = 'cavif';

    /** Velocidade do cavif: 1 (melhor) a 10 (mais rápida). */
    protected static int $avifCliSpeed = 8;

    /** Resultado da checagem do cavif nesta requisição. */
    protected static ?bool $cavifDisponivel = null;

    /**
     * Configure global options for the thumbnail engine.
     *
     * @param array $options [
     *     'cache_dir'     => string, // Directory path where cached thumbnails will be stored
     *     'document_root' => string, // Public document root of the web application
     *     'allowed_dirs'  => array,  // Additional allowed root directories (e.g. storage path)
     *     'default_image' => string, // Fallback image URL or path when requested image does not exist
     *     'quality'       => int,    // Output image quality from 1 to 100
     *     'smart_crop'    => bool,   // Keep faces inside the cropped area (default: true)
     *     'crop_focus'    => string, // center|top|bottom when no face is found (default: center)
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
        if (isset($options['cache_max_age'])) {
            self::$cacheMaxAge = max(0, (int)$options['cache_max_age']);
        }
        if (array_key_exists('smart_crop', $options)) {
            self::$smartCrop = (bool)$options['smart_crop'];
        }
        if (isset($options['crop_focus'])) {
            $focus = strtolower((string)$options['crop_focus']);
            if (in_array($focus, ['center', 'top', 'bottom'], true)) {
                self::$cropFocus = $focus;
            }
        }
        if (isset($options['avif_encoder'])) {
            $encoder = strtolower((string)$options['avif_encoder']);
            if (in_array($encoder, ['auto', 'gd', 'cli', 'off'], true)) {
                self::$avifEncoder = $encoder;
            }
        }
        if (isset($options['avif_cli_path'])) {
            self::$avifCliPath = trim((string)$options['avif_cli_path']);
            self::$cavifDisponivel = null;
        }
        if (isset($options['avif_cli_speed'])) {
            self::$avifCliSpeed = max(1, min(10, (int)$options['avif_cli_speed']));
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

        $avifMode = self::resolveAvifMode();
        $outputExt = $avifMode !== null ? '.avif' : '.webp';
        $outputMime = $avifMode !== null ? 'image/avif' : 'image/webp';
        $downloadName = pathinfo($image, PATHINFO_FILENAME) . $outputExt;

        // CACHE_VERSION entra na chave para que uma mudança na geração (ex.:
        // novo algoritmo de corte) invalide os arquivos já cacheados.
        $thumbHash = md5($image . $w . $h . $quality . $outputExt . self::CACHE_VERSION);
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
                header(self::cacheControlHeader());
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

        [$srcX, $srcY, $srcW, $srcH] = self::cropRectangle($src, $originalWidth, $originalHeight, $w, $h);

        imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, $w, $h, $srcW, $srcH);

        // Escreve no cache e devolve os bytes (AVIF via GD ou via cavif).
        $data = self::writeThumbnail($dst, $thumbPath, $quality, $avifMode);

        if ($data === null) {
            // Codificador AVIF indisponível/falhou: entrega WebP em memória,
            // sem gravar no caminho .avif (o header acompanha o formato real).
            $outputMime = 'image/webp';
            $downloadName = pathinfo($image, PATHINFO_FILENAME) . '.webp';

            ob_start();
            imagewebp($dst, null, $quality);
            $data = (string) ob_get_clean();
        }

        // imagedestroy() é deprecated no PHP 8.5 (e sem efeito desde o 8.0):
        // os recursos GD são liberados sozinhos, então não há o que destruir.

        if ($nocache && file_exists($image)) {
            @unlink($image);
        }

        $modificado = is_file($thumbPath) ? filemtime($thumbPath) : time();

        self::handleBrowserCache(md5($data), gmdate('D, d M Y H:i:s', $modificado) . ' GMT');
        header("Content-Type: " . $outputMime);
        header('Content-Length: ' . strlen($data));
        header(self::cacheControlHeader());
        header('Content-Disposition: inline; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
        echo $data;
        exit();
    }

    /**
     * Header Cache-Control conforme cache_max_age (immutable só para 1 ano+).
     */
    protected static function cacheControlHeader(): string
    {
        $maxAge = max(0, self::$cacheMaxAge);
        $immutable = $maxAge >= 31536000 ? ', immutable' : '';

        return 'Cache-Control: public, max-age=' . $maxAge . $immutable;
    }

    /**
     * Decide como o AVIF será gerado: gd (nativo), cli (cavif) ou null (WebP).
     */
    protected static function resolveAvifMode(): ?string
    {
        $preferencia = self::$avifEncoder;

        if ($preferencia === 'off') {
            return null;
        }

        if ($preferencia === 'gd') {
            return \function_exists('imageavif') ? 'gd' : null;
        }

        if ($preferencia === 'auto' && \function_exists('imageavif')) {
            return 'gd';
        }

        if (self::cavifAvailable()) {
            return 'cli';
        }

        return \function_exists('imageavif') ? 'gd' : null;
    }

    /**
     * Verifica uma única vez por requisição se o cavif responde.
     */
    protected static function cavifAvailable(): bool
    {
        if (self::$cavifDisponivel !== null) {
            return self::$cavifDisponivel;
        }

        self::$cavifDisponivel = false;

        if (self::$avifCliPath === '' || !\function_exists('proc_open')) {
            return false;
        }

        $proc = @proc_open(
            [self::$avifCliPath, '--version'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        if (!\is_resource($proc)) {
            return false;
        }

        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::$cavifDisponivel = (0 === proc_close($proc));

        return self::$cavifDisponivel;
    }

    /**
     * Gera a miniatura no disco e devolve os bytes, ou null se falhar.
     */
    protected static function writeThumbnail($dst, string $thumbPath, int $quality, ?string $avifMode): ?string
    {
        if ($avifMode === 'cli') {
            return self::writeAvifWithCli($dst, $thumbPath, $quality);
        }

        $function = $avifMode === 'gd' ? 'imageavif' : 'imagewebp';

        if (!\function_exists($function) || !@$function($dst, $thumbPath, $quality)) {
            return null;
        }

        ob_start();
        $function($dst, null, $quality);
        $data = (string) ob_get_clean();

        return $data === '' ? null : $data;
    }

    /**
     * Converte para PNG temporário e deixa o cavif gerar o AVIF.
     */
    protected static function writeAvifWithCli($dst, string $thumbPath, int $quality): ?string
    {
        if (!\function_exists('imagepng') || !\function_exists('proc_open')) {
            return null;
        }

        $origem = $thumbPath . '.src' . bin2hex(random_bytes(4)) . '.png';

        // PNG sem compressão: rápido e sem perda antes do encoder.
        if (!@imagepng($dst, $origem, 0)) {
            return null;
        }

        $cmd = [
            self::$avifCliPath,
            '--quality', (string) max(1, min(100, $quality)),
            '--speed', (string) max(1, min(10, self::$avifCliSpeed)),
            '--quiet',
            '--overwrite',
            '--output', $thumbPath,
            $origem,
        ];

        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!\is_resource($proc)) {
            @unlink($origem);
            return null;
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $code = proc_close($proc);

        @unlink($origem);

        if (0 !== $code || !is_file($thumbPath)) {
            @unlink($thumbPath);
            return null;
        }

        $data = @file_get_contents($thumbPath);

        return (false === $data || '' === $data) ? null : $data;
    }

    /**
     * Calcula o retângulo de origem que preenche o destino sem distorcer.
     *
     * Antes o corte era ancorado no canto superior esquerdo (a imagem era
     * desenhada maior que o destino), o que cortava queixo/pescoço. Agora o
     * corte é centralizado e, com smart_crop, deslocado para manter o rosto.
     *
     * @return array{0:int,1:int,2:int,3:int} [x, y, largura, altura] na origem
     */
    protected static function cropRectangle($src, int $oW, int $oH, int $dW, int $dH): array
    {
        if ($oW <= 0 || $oH <= 0 || $dW <= 0 || $dH <= 0) {
            return [0, 0, max(1, $oW), max(1, $oH)];
        }

        $scale = max($dW / $oW, $dH / $oH);
        $srcW  = (int) min($oW, max(1, (int) round($dW / $scale)));
        $srcH  = (int) min($oH, max(1, (int) round($dH / $scale)));

        $x = (int) round(($oW - $srcW) / 2);
        $y = (int) round(($oH - $srcH) / 2);

        if (self::$cropFocus === 'top') {
            $y = 0;
        } elseif (self::$cropFocus === 'bottom') {
            $y = $oH - $srcH;
        }

        if (self::$smartCrop && ($focus = self::detectFocus($src, $oW, $oH)) !== null) {
            [$fx, $fyTop, $fyBottom] = $focus;

            $x = (int) round($fx * $oW - $srcW / 2);

            $topPx    = $fyTop * $oH;
            $bottomPx = $fyBottom * $oH;
            $faceH    = max(1.0, $bottomPx - $topPx);

            if ($faceH > $srcH * 0.85) {
                $y = (int) round(($topPx + $bottomPx) / 2 - $srcH / 2);
            } else {
                $y = (int) round($topPx - 0.10 * $srcH);
            }
        }

        $x = max(0, min($x, $oW - $srcW));
        $y = max(0, min($y, $oH - $srcH));

        return [$x, $y, $srcW, $srcH];
    }

    /**
     * Procura um rosto pela cor da pele (leitura em miniatura, custo baixo).
     *
     * @return array{0:float,1:float,2:float}|null [x do centro, topo, base]
     */
    protected static function detectFocus($src, int $oW, int $oH): ?array
    {
        $tw = 64;
        $th = max(1, (int) round($oH * $tw / $oW));

        $small = @imagecreatetruecolor($tw, $th);
        if (!$small) {
            return null;
        }

        imagecopyresampled($small, $src, 0, 0, 0, 0, $tw, $th, $oW, $oH);

        $sumX = 0;
        $ys   = [];

        for ($y = 0; $y < $th; $y++) {
            for ($x = 0; $x < $tw; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;

                if (self::isSkinTone($r, $g, $b)) {
                    $sumX += $x;
                    $ys[] = $y;
                }
            }
        }

        $total = $tw * $th;
        $n     = count($ys);

        if ($n < max(6, (int) round($total * 0.002)) || $n > (int) round($total * 0.45)) {
            return null;
        }

        sort($ys);

        $fx     = ($sumX / $n) / $tw;
        $top    = $ys[(int) floor(($n - 1) * 0.05)] / $th;
        $bottom = $ys[(int) floor(($n - 1) * 0.80)] / $th;

        return [$fx, $top, $bottom];
    }

    /**
     * Regra clássica de tom de pele em RGB.
     */
    protected static function isSkinTone(int $r, int $g, int $b): bool
    {
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);

        return $r > 95
            && $g > 40
            && $b > 20
            && ($max - $min) > 15
            && abs($r - $g) > 15
            && $r > $g
            && $r > $b;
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
