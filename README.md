# JMultimídia Thumb

A lightweight, high-performance on-the-fly thumbnail generator for PHP with automatic **AVIF** and **WebP** caching, smart cropping, and HTTP 304 conditional cache support.

[![Latest Version](https://img.shields.io/packagist/v/jmultimidia/thumb.svg?style=flat-square)](https://packagist.org/packages/jmultimidia/thumb)
[![Total Downloads](https://img.shields.io/packagist/dt/jmultimidia/thumb.svg?style=flat-square)](https://packagist.org/packages/jmultimidia/thumb)
[![License](https://img.shields.io/badge/license-MIT-blue.svg?style=flat-square)](LICENSE)

---

## Features

- **Next-Gen Formats:** Automatically outputs **AVIF** (with WebP fallback) for minimum payload sizes.
- **Smart Aspect-Ratio Cropping:** Crops and resizes images to exact dimensions without distortion.
- **Face-aware Smart Crop:** Centers the crop on the subject and keeps heads in frame (pure PHP, no OpenCV), so covers do not chop off chins.
- **High-Performance Caching:** Saves generated images to disk and serves cached copies directly.
- **HTTP Cache Headers:** Built-in `Cache-Control`, `ETag`, `Last-Modified`, and `304 Not Modified` browser validation.
- **Download-Friendly:** Sends RFC 6266 `Content-Disposition` so users saving the image keep the original filename.
- **Security Built-In:** Validates real paths to prevent Directory Traversal (LFI) attacks.
- **Zero Framework Lock-in:** Works with vanilla PHP, Bramus Router, Laravel, Slim, Symfony, etc.

---

## Requirements

- PHP >= 8.1
- GD Extension with AVIF / WebP support (`php-gd`)

---

## Installation

```bash
composer require jmultimidia/thumb
```

---

## Quick Start

### 1. Configuration (Optional)

Configure global paths once during application bootstrap (e.g., `index.php` or a service provider):

```php
use JMultimidia\Thumb\Thumb;

Thumb::config([
    'cache_dir'     => __DIR__ . '/storage/images/cache',
    'document_root' => __DIR__ . '/public',
    'default_image' => 'https://example.com/assets/placeholder.png',
    'quality'       => 85,     // 1 to 100
    'avif_encoder'  => 'auto',  // auto|gd|cli|off (see AVIF below)
    'avif_cli_path' => 'cavif', // used when the cli encoder is chosen
    'avif_cli_speed'=> 8,       // 1 (best) .. 10 (fastest)
    'cache_max_age' => 86400,  // browser cache in seconds (default: 1 year)
    'smart_crop'    => true,   // keep faces inside the crop (default: true)
    'crop_focus'    => 'center', // center|top|bottom when no face is found
]);
```

### AVIF without GD support

Some PHP builds ship GD without libavif, so `imageavif()` is missing. In that case
the package can encode AVIF through the [cavif](https://github.com/kornelski/cavif-rs)
CLI, using `proc_open` (no shell, argument array only):

```bash
# Ubuntu/Debian x86_64
curl -sSLo cavif.deb https://github.com/kornelski/cavif-rs/releases/download/v1.8.0/cavif_1.8.0-1_amd64.deb
dpkg -i cavif.deb
```

`avif_encoder` accepts `auto` (GD when available, otherwise cavif),
`gd`, `cli` (force cavif) or `off` (always WebP). If the encoder fails, the
request still returns a WebP image, so the site never breaks.

### Browser cache

`cache_max_age` controls the `Cache-Control` sent with each thumbnail (default:
one year, with `immutable`). Set a shorter value (e.g. `3600`) when the same URL
can be regenerated with different pixels — for instance after changing the crop
algorithm or the quality — so browsers revalidate instead of keeping the old
file. ETag and `304 Not Modified` are always honoured.

### Smart crop

When the requested box has a different aspect ratio than the source, the image
is cropped. The crop is centered by default, and with `smart_crop` enabled the
package looks for skin-tone regions on a 64px thumbnail and anchors the crop on
the subject, keeping a small margin above the head so chins and necks stay in
frame. If no face is found, `crop_focus` decides between `center`, `top` and
`bottom`. It is pure PHP (GD only) and costs a fraction of a millisecond.

### 2. Basic Usage (Vanilla PHP / Procedural)

```php
use JMultimidia\Thumb\Thumb;

// Serves the image directly to the browser and terminates execution
Thumb::serve(
    imagePath: '/storage/images/sample.jpg',
    width: 600,
    height: 300,
    quality: 80
);
```

### 3. Routing Examples

#### Bramus Router
```php
$router->get('/image/thumb/w/(\d+)/h/(\d+)/(.+)', function ($w, $h, $image) {
    \JMultimidia\Thumb\Thumb::serve('/' . ltrim($image, '/'), (int)$w, (int)$h);
});
```

#### Laravel
```php
Route::get('/image/thumb/w/{w}/h/{h}/{image}', function ($w, $h, $image) {
    \JMultimidia\Thumb\Thumb::serve('/' . ltrim($image, '/'), (int)$w, (int)$h);
})->where('image', '.*');
```

---

## License

This package is open-sourced software licensed under the [MIT license](LICENSE).
