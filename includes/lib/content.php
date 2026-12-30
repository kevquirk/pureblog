<?php

declare(strict_types=1);

require_once __DIR__ . '/content-index.php';

function pureblog_with_content_mutation_lock(callable $mutation)
{
    static $handle = null;
    static $depth = 0;

    if ($depth > 0) {
        $depth++;
        try {
            return $mutation();
        } finally {
            $depth--;
        }
    }

    if (!is_dir(PUREBLOG_DATA_PATH)
        && !mkdir(PUREBLOG_DATA_PATH, 0700, true)
        && !is_dir(PUREBLOG_DATA_PATH)) {
        throw new RuntimeException('Unable to create the Pure Blog data directory.');
    }
    $lockPath = PUREBLOG_DATA_PATH . '/content-mutations.lock';
    $handle = fopen($lockPath, 'c');
    if ($handle === false) {
        throw new RuntimeException('Unable to open the content mutation lock.');
    }
    @chmod($lockPath, 0600);
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        $handle = null;
        throw new RuntimeException('Unable to acquire the content mutation lock.');
    }

    $depth = 1;
    try {
        pureblog_cleanup_content_trash();
        return $mutation();
    } finally {
        $depth = 0;
        flock($handle, LOCK_UN);
        fclose($handle);
        $handle = null;
    }
}

function pureblog_atomic_write_file(string $path, string $contents): bool
{
    $directory = dirname($path);
    if (!is_dir($directory)
        && !mkdir($directory, 0755, true)
        && !is_dir($directory)) {
        return false;
    }

    try {
        $suffix = bin2hex(random_bytes(8));
    } catch (Throwable $error) {
        return false;
    }
    $temporaryPath = $directory . '/.' . basename($path) . '.' . $suffix . '.tmp';
    $stream = @fopen($temporaryPath, 'x+b');
    if ($stream === false) {
        return false;
    }

    $written = 0;
    $complete = false;
    $length = strlen($contents);
    try {
        while ($written < $length) {
            $chunk = fwrite($stream, substr($contents, $written));
            if ($chunk === false || $chunk === 0) {
                return false;
            }
            $written += $chunk;
        }
        if (!fflush($stream)) {
            return false;
        }
        if (function_exists('fsync') && !fsync($stream)) {
            return false;
        }
        $complete = true;
    } finally {
        fclose($stream);
        if (!$complete) {
            @unlink($temporaryPath);
        }
    }

    $permissions = is_file($path) ? (fileperms($path) & 0777) : 0644;
    @chmod($temporaryPath, $permissions);
    if (!@rename($temporaryPath, $path)) {
        @unlink($temporaryPath);
        return false;
    }
    clearstatcache(true, $path);
    return true;
}

function pureblog_remove_tree(string $path): bool
{
    if (!file_exists($path)) return true;
    if (is_file($path) || is_link($path)) return @unlink($path);
    $items = scandir($path);
    if ($items === false) return false;
    $removed = true;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        if (!pureblog_remove_tree($path . '/' . $item)) $removed = false;
    }
    return @rmdir($path) && $removed;
}

function pureblog_cleanup_content_trash(): void
{
    $trashDirectory = PUREBLOG_DATA_PATH . '/content-trash';
    if (!is_dir($trashDirectory)) return;
    foreach (scandir($trashDirectory) ?: [] as $item) {
        if ($item === '.' || $item === '..') continue;
        pureblog_remove_tree($trashDirectory . '/' . $item);
    }
    @rmdir($trashDirectory);
}

function pureblog_stage_content_delete(string $contentPath, string $imageDirectory): bool
{
    try {
        $suffix = bin2hex(random_bytes(8));
    } catch (Throwable) {
        return false;
    }
    $trashDirectory = PUREBLOG_DATA_PATH . '/content-trash';
    if (!is_dir($trashDirectory)
        && !mkdir($trashDirectory, 0700, true)
        && !is_dir($trashDirectory)) return false;
    @chmod($trashDirectory, 0700);
    $stagedContent = $trashDirectory . '/' . basename($contentPath) . '.' . $suffix;
    $stagedImages = $trashDirectory . '/images-' . $suffix;
    if (!rename($contentPath, $stagedContent)) return false;
    if (is_dir($imageDirectory) && !rename($imageDirectory, $stagedImages)) {
        @rename($stagedContent, $contentPath);
        return false;
    }
    if (!pureblog_remove_tree($stagedContent) || !pureblog_remove_tree($stagedImages)) {
        error_log('Pure Blog could not fully remove staged content trash.');
    }
    return true;
}

// ---------------------------------------------------------------------------
// Config admin helpers
// ---------------------------------------------------------------------------

function save_config(array $config): bool
{
    $saved = pureblog_with_content_mutation_lock(static function () use ($config): bool {
        $data = "<?php\nreturn " . var_export($config, true) . ";\n";
        return pureblog_atomic_write_file(PUREBLOG_CONFIG_PATH, $data);
    });
    if ($saved) {
        clearstatcache(true, PUREBLOG_CONFIG_PATH);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate(PUREBLOG_CONFIG_PATH, true);
        }
        if (function_exists('load_config')) {
            load_config(true);
        }
        if (function_exists('cache_clear')) {
            cache_clear();
        }
    }
    return $saved;
}

function is_installed(): bool
{
    if (!file_exists(PUREBLOG_CONFIG_PATH)) {
        return false;
    }

    $config = load_config();
    return !empty($config['admin_password_hash']);
}

function require_configured_site(): void
{
    if (is_installed()) return;
    if (PHP_SAPI === 'cli') throw new RuntimeException('Site configuration is unavailable.');
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Site configuration is unavailable.\n");
}

// ---------------------------------------------------------------------------
// URL and output helpers
// ---------------------------------------------------------------------------

function base_path(): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    if (PHP_SAPI === 'cli-server') {
        return $cached = '';
    }

    $config = load_config();
    $configuredBase = trim((string) ($config['base_url'] ?? ''));
    if ($configuredBase !== '') {
        $parsed = parse_url($configuredBase);
        if (is_array($parsed)) {
            return $cached = rtrim((string) ($parsed['path'] ?? ''), '/');
        }
    }

    // Derive path prefix from the project root relative to the document root.
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
    $appRoot = realpath(PUREBLOG_BASE_PATH) ?: PUREBLOG_BASE_PATH;
    if ($docRoot !== '' && str_starts_with($appRoot, $docRoot)) {
        $rel = substr($appRoot, strlen($docRoot));
        $rel = str_replace('\\', '/', $rel);
        return $cached = rtrim($rel, '/');
    }

    return $cached = '';
}

function get_base_url(): string
{
    if (PHP_SAPI === 'cli-server') {
        return 'http://localhost:8000';
    }

    $config = load_config();
    $configuredBase = trim((string) ($config['base_url'] ?? ''));
    if ($configuredBase !== '') {
        $parsed = parse_url($configuredBase);
        if (is_array($parsed) && !empty($parsed['scheme']) && !empty($parsed['host'])) {
            return rtrim($configuredBase, '/');
        }
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
    $host = strtolower($host);
    if (!preg_match('/^[a-z0-9.-]+(:\d+)?$/', $host)) {
        $host = 'localhost';
    }

    return $scheme . '://' . $host . base_path();
}

function pureblog_valid_base_url(string $url): bool
{
    $parts = parse_url(trim($url));
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user'], $parts['pass'], $parts['query'], $parts['fragment'])) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) $parts['host']);
    return $scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true));
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function font_stack_css(string $fontStack): string
{
    return match ($fontStack) {
        'serif' => '"Merriweather", Georgia, Times, "Times New Roman", serif',
        'mono'  => '"Iosevka", ui-monospace, "Cascadia Code", "Source Code Pro", Menlo, Consolas, "DejaVu Sans Mono", monospace',
        default => '"Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif',
    };
}

function font_stack_url(string $fontStack): ?string
{
    return null;
}

/**
 * Resolve the TrueType font path for dynamic OG image generation with hook override support.
 *
 * @param array<string, mixed> $context
 */
function get_og_image_font_path(string $fontStack, array $context = []): ?string
{
    $defaultFile = match ($fontStack) {
        'mono'  => PUREBLOG_BASE_PATH . '/assets/fonts/iosevka/Iosevka-Bold.ttf',
        'serif' => PUREBLOG_BASE_PATH . '/assets/fonts/merriweather/Merriweather-Bold.ttf',
        default => PUREBLOG_BASE_PATH . '/assets/fonts/inter/Inter-Bold.ttf',
    };

    $resolved = apply_filter('on_og_image_font', $defaultFile, $context);
    if (is_string($resolved) && is_file($resolved) && is_readable($resolved)) {
        return $resolved;
    }

    return is_file($defaultFile) && is_readable($defaultFile) ? $defaultFile : null;
}

/**
 * Get the dynamic Open Graph banner image URL for a post, page, or homepage.
 *
 * @param array<string, mixed>|null $post
 * @param array<string, mixed>|null $page
 */
function get_dynamic_og_image_url(?array $post = null, ?array $page = null): string
{
    if (is_array($post) && !empty($post['slug'])) {
        return get_base_url() . '/og-image.php?type=post&slug=' . urlencode((string) $post['slug']);
    }
    if (is_array($page) && !empty($page['slug'])) {
        return get_base_url() . '/og-image.php?type=page&slug=' . urlencode((string) $page['slug']);
    }
    return get_base_url() . '/og-image.php?type=home';
}

/**
 * Validate that a resolved path is within the allowed base directory.
 */
function validate_image_path(string $baseDir, string $targetPath): bool
{
    $resolvedBase = realpath($baseDir);
    $resolvedTarget = realpath($targetPath);
    if ($resolvedBase === false || $resolvedTarget === false) {
        return false;
    }
    return str_starts_with($resolvedTarget, $resolvedBase . DIRECTORY_SEPARATOR);
}

/**
 * Validate that a slug is safe for use as an image folder name.
 */
function is_safe_image_slug(string $slug): bool
{
    return $slug !== '' && preg_match('/^[\p{L}\p{N}\-_]+$/u', $slug) === 1;
}

function strip_image_metadata(string $path, string $mimeType): void
{
    $ext = pathinfo($path, PATHINFO_EXTENSION);
    $tmpPath = $path . '.tmp' . ($ext !== '' ? '.' . $ext : '');

    if (class_exists('Imagick')) {
        try {
            $img = new Imagick($path);
            $img->stripImage();
            if ($img->writeImage($tmpPath) && is_file($tmpPath) && filesize($tmpPath) > 0) {
                @rename($tmpPath, $path);
            } else {
                @unlink($tmpPath);
            }
            $img->destroy();
        } catch (Throwable $e) {
            @unlink($tmpPath);
            // silently fail — upload still succeeds
        }
        return;
    }

    // GD fallback: re-encoding drops all metadata
    [$loader, $saver] = match($mimeType) {
        'image/jpeg' => ['imagecreatefromjpeg', fn($i, $dest) => imagejpeg($i, $dest, 90)],
        'image/png'  => ['imagecreatefrompng',  fn($i, $dest) => imagepng($i, $dest)],
        'image/webp' => ['imagecreatefromwebp', fn($i, $dest) => imagewebp($i, $dest)],
        default      => [null, null],
    };

    if ($loader === null || !function_exists($loader)) {
        return;
    }

    try {
        $img = @$loader($path);
        if ($img === false) {
            return;
        }

        if ($mimeType === 'image/png' || $mimeType === 'image/webp') {
            imagealphablending($img, false);
            imagesavealpha($img, true);
        }

        if (@$saver($img, $tmpPath) && is_file($tmpPath) && filesize($tmpPath) > 0) {
            @rename($tmpPath, $path);
        } else {
            @unlink($tmpPath);
        }
    } catch (Throwable $e) {
        @unlink($tmpPath);
    }
}

/**
 * Generate a resized thumbnail for an admin image preview.
 */
function generate_image_thumbnail(string $sourcePath, string $thumbPath, int $maxSize = 300): bool
{
    if (!is_file($sourcePath) || $maxSize < 1) {
        return false;
    }

    if (!class_exists('Imagick') && !extension_loaded('gd')) {
        return false;
    }

    $thumbDir = dirname($thumbPath);
    if (!is_dir($thumbDir) && !@mkdir($thumbDir, 0755, true)) {
        return false;
    }

    $ext = pathinfo($thumbPath, PATHINFO_EXTENSION);
    $tmpPath = $thumbPath . '.' . bin2hex(random_bytes(6)) . '.tmp' . ($ext !== '' ? '.' . $ext : '');
    $copyOriginalAtomically = static function () use ($sourcePath, $thumbPath, $tmpPath): bool {
        if (!@copy($sourcePath, $tmpPath) || !is_file($tmpPath) || filesize($tmpPath) < 1) {
            @unlink($tmpPath);
            return false;
        }
        if (!@rename($tmpPath, $thumbPath)) {
            @unlink($tmpPath);
            return false;
        }
        return true;
    };

    $sizeInfo = @getimagesize($sourcePath);
    $isPotentiallyAnimated = is_array($sizeInfo)
        && in_array((string) ($sizeInfo['mime'] ?? ''), ['image/gif', 'image/webp'], true);
    if (is_array($sizeInfo) && isset($sizeInfo[0], $sizeInfo[1])) {
        $infoW = (int) $sizeInfo[0];
        $infoH = (int) $sizeInfo[1];
        if (!$isPotentiallyAnimated && $infoW > 0 && $infoH > 0 && $infoW <= $maxSize && $infoH <= $maxSize) {
            return $copyOriginalAtomically();
        }
        // Guard against extreme dimensions (>36 MP) when falling back to GD to avoid fatal OOM errors.
        if (!class_exists('Imagick') && ($infoW * $infoH) > 36_000_000) {
            return false;
        }
    }

    if (class_exists('Imagick')) {
        try {
            $img = new Imagick();
            // Append [0] so animated GIFs/WebPs only decode the first frame instead of all frames into RAM.
            $img->readImage($sourcePath . '[0]');
            $w = $img->getImageWidth();
            $h = $img->getImageHeight();
            if ($w <= 0 || $h <= 0) {
                $img->destroy();
                return false;
            }
            if (!$isPotentiallyAnimated && $w <= $maxSize && $h <= $maxSize) {
                $img->destroy();
                return $copyOriginalAtomically();
            }
            $img->thumbnailImage($maxSize, $maxSize, true);
            $ok = $img->writeImage($tmpPath) && is_file($tmpPath) && filesize($tmpPath) > 0;
            $img->destroy();
            if ($ok) {
                return @rename($tmpPath, $thumbPath);
            }
            @unlink($tmpPath);
        } catch (Throwable $e) {
            @unlink($tmpPath);
        }
        return false;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($sourcePath) ?: '';

    [$loader, $saver] = match($mimeType) {
        'image/jpeg' => ['imagecreatefromjpeg', fn($i, $dest) => imagejpeg($i, $dest, 82)],
        'image/png'  => ['imagecreatefrompng',  fn($i, $dest) => imagepng($i, $dest)],
        'image/webp' => ['imagecreatefromwebp', fn($i, $dest) => imagewebp($i, $dest, 82)],
        'image/gif'  => ['imagecreatefromgif',  fn($i, $dest) => imagegif($i, $dest)],
        'image/avif' => ['imagecreatefromavif', fn($i, $dest) => function_exists('imageavif') ? imageavif($i, $dest, 82) : false],
        default      => [null, null],
    };

    if ($loader === null || !function_exists($loader)) {
        return false;
    }

    try {
        $srcImg = @$loader($sourcePath);
        if ($srcImg === false) {
            return false;
        }

        $w = imagesx($srcImg);
        $h = imagesy($srcImg);
        if ($w <= 0 || $h <= 0) {
            return false;
        }

        if (!$isPotentiallyAnimated && $w <= $maxSize && $h <= $maxSize) {
            return $copyOriginalAtomically();
        }

        $ratio = min(1, $maxSize / $w, $maxSize / $h);
        $newW = max(1, (int) round($w * $ratio));
        $newH = max(1, (int) round($h * $ratio));

        $dstImg = imagecreatetruecolor($newW, $newH);
        if ($dstImg === false) {
            return false;
        }

        if (in_array($mimeType, ['image/png', 'image/webp', 'image/gif', 'image/avif'], true)) {
            imagealphablending($dstImg, false);
            imagesavealpha($dstImg, true);
            $transparent = imagecolorallocatealpha($dstImg, 0, 0, 0, 127);
            if ($transparent !== false) {
                imagefilledrectangle($dstImg, 0, 0, $newW, $newH, $transparent);
            }
        }

        if (!imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $newW, $newH, $w, $h)) {
            return false;
        }

        if (@$saver($dstImg, $tmpPath) && is_file($tmpPath) && filesize($tmpPath) > 0) {
            return @rename($tmpPath, $thumbPath);
        }
        @unlink($tmpPath);
    } catch (Throwable $e) {
        @unlink($tmpPath);
    }

    return false;
}

/**
 * Get the thumbnail URL for an image in a slug folder, deferring generation to thumb.php if missing.
 */
function get_image_thumb_url(string $slug, string $filename): string
{
    $fullUrl = base_path() . '/content/images/' . $slug . '/' . $filename;
    $thumbUrl = base_path() . '/content/images/' . $slug . '/thumbs/' . $filename;
    $sourcePath = PUREBLOG_CONTENT_IMAGES_PATH . '/' . $slug . '/' . $filename;
    $thumbPath = PUREBLOG_CONTENT_IMAGES_PATH . '/' . $slug . '/thumbs/' . $filename;

    if (is_file($thumbPath) && filesize($thumbPath) > 0) {
        return $thumbUrl;
    }

    if (is_file($sourcePath) && (class_exists('Imagick') || extension_loaded('gd'))) {
        return base_path() . '/admin/thumb.php?slug=' . urlencode($slug) . '&file=' . urlencode($filename);
    }

    return $fullUrl;
}

function slugify(string $value): string
{
    $value = trim($value);
    if (function_exists('mb_strtolower')) {
        $value = mb_strtolower($value, 'UTF-8');
    } else {
        $value = strtolower($value);
    }

    // Transliterate common diacritics to ASCII equivalents
    $value = strtr($value, [
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a',
        'æ' => 'ae', 'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e',
        'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ø' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ý' => 'y',
        'ÿ' => 'y',
    ]);

    $value = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $value) ?? '';
    $value = preg_replace('/[\s-]+/u', '-', $value) ?? '';

    return trim($value, '-');
}

// ---------------------------------------------------------------------------
// Date and timezone helpers
// ---------------------------------------------------------------------------

function normalize_date_value(string $value): ?string
{
    if ($value === '') {
        return null;
    }

    $formats = [
        'Y-m-d H:i',
        'Y-m-d H:i:s',
        'Y-m-d\\TH:i:s.u\\Z',
        'Y-m-d\\TH:i:s\\Z',
        'Y-m-d\\TH:i:s.uP',
        'Y-m-d\\TH:i:sP',
    ];

    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $value);
        if ($dt instanceof DateTime) {
            return $dt->format('Y-m-d H:i');
        }
    }

    $timestamp = strtotime($value);
    if ($timestamp !== false) {
        return date('Y-m-d H:i', $timestamp);
    }

    return null;
}

function site_timezone_identifier(array $config): string
{
    $timezone = trim((string) ($config['timezone'] ?? ''));
    if ($timezone === '') {
        return date_default_timezone_get();
    }

    return in_array($timezone, DateTimeZone::listIdentifiers(), true)
        ? $timezone
        : date_default_timezone_get();
}

function site_timezone_object(array $config): DateTimeZone
{
    return new DateTimeZone(site_timezone_identifier($config));
}

function site_date_format(array $config): string
{
    $format = trim((string) ($config['date_format'] ?? ''));
    return $format !== '' ? $format : 'F j, Y';
}

function current_site_datetime_for_storage(array $config): string
{
    return (new DateTimeImmutable('now', site_timezone_object($config)))->format('Y-m-d H:i');
}

function parse_post_datetime_with_timezone(?string $value, array $config): ?DateTimeImmutable
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return null;
    }

    $tz = site_timezone_object($config);
    $formats = [
        'Y-m-d H:i',
        'Y-m-d H:i:s',
        'Y-m-d\\TH:i:s.u\\Z',
        'Y-m-d\\TH:i:s\\Z',
        'Y-m-d\\TH:i:s.uP',
        'Y-m-d\\TH:i:sP',
    ];

    foreach ($formats as $format) {
        $dt = DateTimeImmutable::createFromFormat($format, $raw, $tz);
        if ($dt instanceof DateTimeImmutable) {
            return $dt->setTimezone($tz);
        }
    }

    $timestamp = strtotime($raw);
    if ($timestamp === false) {
        return null;
    }

    return (new DateTimeImmutable('@' . $timestamp))->setTimezone($tz);
}

function format_post_date_for_display(?string $value, array $config): string
{
    return format_datetime_for_display($value, $config, null);
}

function format_datetime_for_display(?string $value, array $config, ?string $format = null): string
{
    $dt = parse_post_datetime_with_timezone($value, $config);
    if (!$dt) {
        return '';
    }

    $effectiveFormat = $format !== null && trim($format) !== '' ? $format : site_date_format($config);
    return _lang_translate_date($dt->format($effectiveFormat));
}

function calculate_reading_time(string $content): string
{
    $wordCount = str_word_count(strip_tags($content));
    $minutes = max(1, (int) ceil($wordCount / 200));
    return t('frontend.reading_time', ['n' => $minutes]);
}

function relative_time(int $timestamp): string
{
    $diff = max(0, time() - $timestamp);
    if ($diff < 60) {
        return t('admin.dashboard.time_just_now');
    }
    if ($diff < 3600) {
        $n = (int) floor($diff / 60);
        return t($n === 1 ? 'admin.dashboard.time_minute_ago' : 'admin.dashboard.time_minutes_ago', ['n' => $n]);
    }
    if ($diff < 86400) {
        $n = (int) floor($diff / 3600);
        return t($n === 1 ? 'admin.dashboard.time_hour_ago' : 'admin.dashboard.time_hours_ago', ['n' => $n]);
    }
    $n = (int) floor($diff / 86400);
    return t($n === 1 ? 'admin.dashboard.time_day_ago' : 'admin.dashboard.time_days_ago', ['n' => $n]);
}

function format_post_date_for_rss(?string $value, array $config): string
{
    $dt = parse_post_datetime_with_timezone($value, $config);
    if (!$dt) {
        return (new DateTimeImmutable('now', site_timezone_object($config)))->format(DATE_RSS);
    }

    return $dt->format(DATE_RSS);
}

// ---------------------------------------------------------------------------
// Post scheduler
// ---------------------------------------------------------------------------

function publish_scheduled_posts(): int
{
    return pureblog_with_content_mutation_lock(
        static fn(): int => publish_scheduled_posts_locked()
    );
}

function publish_scheduled_posts_locked(): int
{
    $config = load_config();
    $now = new DateTimeImmutable('now', site_timezone_object($config));
    $count = 0;

    foreach (get_all_posts(true) as $candidate) {
        if (($candidate['status'] ?? '') !== 'scheduled') {
            continue;
        }
        $dt = parse_post_datetime_with_timezone($candidate['date'] ?? '', $config);
        if ($dt === null || $dt > $now) {
            continue;
        }
        $post = $candidate;
        $post['status'] = 'published';

        $saveError = '';
        if (save_post($post, $post['slug'], $post['date'], 'scheduled', $saveError)) {
            $count++;
        }
    }

    return $count;
}

// ---------------------------------------------------------------------------
// Post and page I/O
// ---------------------------------------------------------------------------

function _build_front_matter_lines(array $frontMatter): array
{
    $frontLines = ["---"];
    foreach ($frontMatter as $key => $value) {
        if ($key === 'tags') {
            $value = '[' . implode(', ', $value) . ']';
            $frontLines[] = $key . ': ' . $value;
        } elseif (is_string($value) && strpos($value, "\n") !== false) {
            $frontLines[] = $key . ': |';
            $value = str_replace("\r", '', $value);
            $lines = explode("\n", $value);
            foreach ($lines as $line) {
                $frontLines[] = '  ' . $line;
            }
        } else {
            $frontLines[] = $key . ': ' . (string) $value;
        }
    }
    $frontLines[] = "---";
    return $frontLines;
}

function _parse_front_matter_lines(array $lines): array
{
    $frontMatter = [];
    $listKey = null;
    $blockKey = null;
    $blockLines = [];
    $blockIndent = 0;

    foreach ($lines as $line) {
        if ($blockKey !== null) {
            if ($line === '' || rtrim($line) === '') {
                $blockLines[] = '';
                continue;
            }
            if (preg_match('/^(\s+)(.*)$/', $line, $matches)) {
                $indent = strlen($matches[1]);
                if ($blockIndent === 0) {
                    $blockIndent = $indent;
                }
                if ($indent >= $blockIndent) {
                    $blockLines[] = substr($line, $blockIndent);
                    continue;
                }
            }
            $frontMatter[$blockKey] = implode("\n", $blockLines);
            $blockKey = null;
            $blockLines = [];
            $blockIndent = 0;
        }

        $trimmedLine = rtrim($line);
        if ($trimmedLine === '') {
            continue;
        }

        if ($listKey !== null) {
            if (preg_match('/^\s*-\s*(.+)$/', $trimmedLine, $matches)) {
                $item = trim($matches[1], " \t\"'");
                if ($item !== '') {
                    $frontMatter[$listKey][] = $item;
                }
                continue;
            }
            $listKey = null;
        }

        if (strpos($trimmedLine, ':') === false) {
            continue;
        }

        [$key, $value] = array_map('trim', explode(':', $trimmedLine, 2));
        if ($key === '') {
            continue;
        }

        if ($value === '|') {
            $blockKey = $key;
            $blockLines = [];
            $blockIndent = 0;
            continue;
        }

        if ($value === '') {
            if (in_array($key, ['tags', 'categories'], true)) {
                $listKey = $key;
                $frontMatter[$key] = $frontMatter[$key] ?? [];
                continue;
            }
            $frontMatter[$key] = '';
            continue;
        }

        if ($key === 'date') {
            $value = trim($value, "\"'");
            $normalized = normalize_date_value($value);
            $frontMatter[$key] = $normalized ?? $value;
        } elseif ($key === 'tags' || $key === 'categories') {
            $value = trim($value, "[] ");
            $tags = $value === '' ? [] : array_map('trim', explode(',', $value));
            $frontMatter[$key] = array_filter($tags, fn($tag) => $tag !== '');
        } elseif ($key === 'description') {
            $frontMatter[$key] = $value;
        } elseif ($key === 'include_in_nav') {
            $frontMatter[$key] = in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        } else {
            $frontMatter[$key] = $value;
        }
    }

    if ($blockKey !== null) {
        $frontMatter[$blockKey] = implode("\n", $blockLines);
    }

    if (!empty($frontMatter['categories'])) {
        $categoryTags = is_array($frontMatter['categories']) ? $frontMatter['categories'] : [];
        $existingTags = $frontMatter['tags'] ?? [];
        $frontMatter['tags'] = array_values(array_unique(array_merge($existingTags, $categoryTags)));
    }

    return $frontMatter;
}

function parse_post_file(string $filepath): array
{
    $raw = file_get_contents($filepath);
    if ($raw === false) {
        return ['front_matter' => [], 'content' => ''];
    }

    $raw = str_replace("\r\n", "\n", $raw);
    $frontMatter = [];
    $content = $raw;

    if (str_starts_with($raw, "---\n")) {
        $parts = explode("\n---\n", $raw, 2);
        if (count($parts) === 2) {
            $frontMatter = _parse_front_matter_lines(explode("\n", trim($parts[0], "-\n")));
            $content = $parts[1];
        }
    }

    return [
        'front_matter' => $frontMatter,
        'content' => ltrim($content),
    ];
}

function parse_post_meta_only(string $filepath): array
{
    $fh = @fopen($filepath, 'r');
    if ($fh === false) {
        return [];
    }

    $firstLine = fgets($fh);
    if ($firstLine === false || rtrim($firstLine) !== '---') {
        fclose($fh);
        return [];
    }

    $lines = [];
    while (($line = fgets($fh)) !== false) {
        $trimmed = rtrim($line);
        if ($trimmed === '---') {
            break;
        }
        $lines[] = $trimmed;
    }
    fclose($fh);

    return _parse_front_matter_lines($lines);
}

function get_all_posts_meta(bool $includeDrafts = false, bool $bustCache = false): array
{
    static $all = null;
    static $published = null;
    static $loadedGeneration = null;
    $generation = pureblog_content_index_generation();
    if ($bustCache || $loadedGeneration !== $generation) {
        $all = null;
        $published = null;
        $loadedGeneration = $generation;
    }
    if ($all === null) {
        $all = array_map(static function (array $post): array {
            unset($post['content']);
            return $post;
        }, pureblog_content_index_rows('post', true));
        $published = array_values(array_filter($all, fn($p) => ($p['status'] ?? 'draft') === 'published'));
    }

    return $includeDrafts ? $all : $published;
}

function get_all_posts(bool $includeDrafts = false, bool $bustCache = false): array
{
    static $all = null;
    static $published = null;
    static $loadedGeneration = null;
    $generation = pureblog_content_index_generation();
    if ($bustCache || $loadedGeneration !== $generation) {
        $all = null;
        $published = null;
        $loadedGeneration = $generation;
    }
    if ($all === null) {
        $all = pureblog_content_index_rows('post', true);
        $published = array_values(array_filter($all, fn($p) => ($p['status'] ?? 'draft') === 'published'));
    }

    return $includeDrafts ? $all : $published;
}

function get_post_by_slug(string $slug, bool $includeDrafts = false): ?array
{
    return pureblog_content_index_by_slug('post', $slug, $includeDrafts);
}

function get_adjacent_posts_by_slug(string $slug, bool $includeDrafts = false): array
{
    $posts = get_all_posts($includeDrafts);
    $count = count($posts);
    for ($i = 0; $i < $count; $i++) {
        if (($posts[$i]['slug'] ?? '') !== $slug) {
            continue;
        }

        return [
            'previous' => $posts[$i + 1] ?? null,
            'next' => $posts[$i - 1] ?? null,
        ];
    }

    return [
        'previous' => null,
        'next' => null,
    ];
}

function get_all_pages(bool $includeDrafts = false, bool $bustCache = false): array
{
    static $all = null;
    static $published = null;
    static $loadedGeneration = null;
    $generation = pureblog_content_index_generation();
    if ($bustCache || $loadedGeneration !== $generation) {
        $all = null;
        $published = null;
        $loadedGeneration = $generation;
    }
    if ($all === null) {
        $all = pureblog_content_index_rows('page', true);
        $published = array_values(array_filter($all, fn($p) => ($p['status'] ?? 'draft') === 'published'));
    }

    return $includeDrafts ? $all : $published;
}

function get_page_by_slug(string $slug, bool $includeDrafts = false): ?array
{
    return pureblog_content_index_by_slug('page', $slug, $includeDrafts);
}

function save_page(array &$page, ?string $originalSlug = null, ?string $originalStatus = null, ?string &$error = null, bool $preserveMetadata = false): bool
{
    $saved = pureblog_with_content_mutation_lock(
        static function () use (&$page, $originalSlug, $originalStatus, &$error, $preserveMetadata): bool {
            return save_page_locked($page, $originalSlug, $originalStatus, $error, $preserveMetadata);
        }
    );
    if (!$saved) return false;

    $slug = (string) $page['slug'];
    $status = (string) ($page['status'] ?? 'draft');
    $wasPublished = $originalStatus === 'published';
    if ($status === 'published') {
        call_hook('on_page_updated', [$slug]);
        if (!$wasPublished) call_hook('on_page_published', [$slug]);
        if ($wasPublished && $originalSlug !== null && $originalSlug !== '' && $originalSlug !== $slug) {
            call_hook('on_page_deleted', [$originalSlug]);
        }
    } elseif ($wasPublished) {
        call_hook('on_page_deleted', [$slug]);
    }
    webmention_sender_content_saved('page', $page, $originalSlug, $originalStatus);
    return true;
}

// Keep legacy fields (including categories) and their formatting on text-only edits.
function page_preserved_header(string $path, string $title): ?string
{
    $raw = file_get_contents($path);
    if ($raw === false) return null;
    $parts = explode("\n---\n", str_replace("\r\n", "\n", $raw), 2);
    if (count($parts) !== 2 || !str_starts_with($parts[0], "---\n")) return null;
    $lines = explode("\n", $parts[0]);
    $front = _parse_front_matter_lines(array_slice($lines, 1));
    if (($front['title'] ?? null) === $title) return $parts[0] . "\n---";
    foreach ($lines as &$line) {
        if (str_starts_with($line, 'title:')) $line = 'title: ' . $title;
    }
    unset($line);
    $front['title'] = $title;
    if (_parse_front_matter_lines(array_slice($lines, 1)) !== $front) return null;
    return implode("\n", $lines) . "\n---";
}

function save_page_locked(array &$page, ?string $originalSlug = null, ?string $originalStatus = null, ?string &$error = null, bool $preserveMetadata = false): bool
{
    $error = null;
    $title = trim($page['title'] ?? '');
    $slug = trim($page['slug'] ?? '');
    $status = trim($page['status'] ?? 'draft');
    $description = trim($page['description'] ?? '');
    $includeInNav = (bool) ($page['include_in_nav'] ?? true);
    $customFields = is_array($page['custom_fields'] ?? null) ? $page['custom_fields'] : [];
    $content = str_replace("\r", '', $page['content'] ?? '');
    if (!$preserveMetadata) $content = plus_apply_media_alts_to_markdown($content, $title . "\n" . $description);
    $page['content'] = $content;

    $slug = slugify($slug === '' ? $title : $slug);

    if ($slug !== '') {
        $baseSlug = $slug;
        $suffix = 2;
        while (slug_in_use($slug, 'page', $originalSlug)) {
            $slug = $baseSlug . '-' . $suffix;
            $suffix++;
        }
    }
    if ($preserveMetadata && $slug !== $originalSlug) {
        $error = 'Cannot change page route during text edit.';
        return false;
    }
    $page['slug'] = $slug;

    $renamedImageFolder = null;
    if ($originalSlug !== null && $originalSlug !== '' && $originalSlug !== $slug) {
        $oldImageFolder = PUREBLOG_BASE_PATH . '/content/images/' . $originalSlug;
        $newImageFolder = PUREBLOG_BASE_PATH . '/content/images/' . $slug;
        if (is_dir($oldImageFolder)) {
            if (file_exists($newImageFolder) || !rename($oldImageFolder, $newImageFolder)) {
                $error = 'Unable to move the page image folder.';
                return false;
            }
            $renamedImageFolder = [$newImageFolder, $oldImageFolder];
        }

        if (isset($page['content'])) {
            $page['content'] = str_replace(
                '/content/images/' . $originalSlug . '/',
                '/content/images/' . $slug . '/',
                $page['content']
            );
            $content = str_replace("\r", '', $page['content']);
        }

        if (isset($page['feature_image']) && $page['feature_image'] !== '') {
            $page['feature_image'] = str_replace(
                '/content/images/' . $originalSlug . '/',
                '/content/images/' . $slug . '/',
                $page['feature_image']
            );
        }
    }

    $filename = $slug . '.md';
    $path = PUREBLOG_PAGES_PATH . '/' . $filename;

    $featureImage = trim($page['feature_image'] ?? '');

    $frontMatter = [
        'title' => $title,
        'slug' => $slug,
        'status' => $status,
        'description' => $description,
        'include_in_nav' => $includeInNav ? 'true' : 'false',
    ];

    if ($featureImage !== '') {
        $frontMatter['feature_image'] = $featureImage;
    }

    foreach ($customFields as $fieldName => $fieldValue) {
        $fieldName = trim((string) $fieldName);
        if ($fieldName !== '') {
            $frontMatter[$fieldName] = trim((string) $fieldValue);
        }
    }

    $header = $preserveMetadata ? page_preserved_header($path, $title)
        : implode("\n", _build_front_matter_lines($frontMatter));
    if ($header === null) {
        $error = 'Cannot preserve page metadata.';
        return false;
    }
    $body = $header . "\n\n" . ltrim($content) . "\n";

    if (!is_dir(PUREBLOG_PAGES_PATH)) {
        mkdir(PUREBLOG_PAGES_PATH, 0755, true);
    }

    $existingPath = null;
    if ($originalSlug !== null && $originalSlug !== $slug) {
        $existingPath = PUREBLOG_PAGES_PATH . '/' . $originalSlug . '.md';
        if (!is_file($existingPath)) {
            $existingPath = null;
        }
    }

    pureblog_content_index_prepare_mutation();
    if (!pureblog_atomic_write_file($path, $body)) {
        if ($renamedImageFolder !== null) {
            @rename($renamedImageFolder[0], $renamedImageFolder[1]);
        }
        $error = 'Unable to write page file.';
        return false;
    }

    if ($existingPath && $existingPath !== $path) {
        if (!unlink($existingPath)) {
            @unlink($path);
            if ($renamedImageFolder !== null) {
                @rename($renamedImageFolder[0], $renamedImageFolder[1]);
            }
            $error = 'Page saved, but could not remove the old file. Check permissions.';
            return false;
        }
    }

    pureblog_content_index_upsert('page', $path, $existingPath !== null ? basename($existingPath) : null);
    get_all_pages(true, true);
    build_search_index();
    cache_clear();
    return true;
}

function delete_page_by_slug(string $slug): bool
{
    $deleted = pureblog_with_content_mutation_lock(
        static fn(): bool => delete_page_by_slug_locked($slug)
    );
    if ($deleted) webmention_sender_content_deleted('page', $slug);
    return $deleted;
}

function delete_page_by_slug_locked(string $slug): bool
{
    $path = PUREBLOG_PAGES_PATH . '/' . $slug . '.md';
    if (!is_file($path)) {
        return false;
    }

    $imageDir = PUREBLOG_CONTENT_IMAGES_PATH . '/' . $slug;
    pureblog_content_index_prepare_mutation();
    $deleted = pureblog_stage_content_delete($path, $imageDir);
    if (!$deleted) {
        return false;
    }
    pureblog_content_index_delete('page', $slug);
    get_all_pages(true, true);
    build_search_index();
    cache_clear();
    return true;
}

function post_custom_front_matter_fields(array $post): array
{
    $reserved = array_fill_keys(array_merge([
        'title', 'slug', 'date', 'timestamp', 'status', 'tags', 'description', 'content', 'path',
        'layout', 'layout_fields', 'feature_image', 'categories', 'social_announce', 'content_signature',
    ], post_protocol_metadata_fields()), true);
    $fields = [];
    foreach ($post as $fieldName => $fieldValue) {
        if (is_string($fieldName) && !isset($reserved[$fieldName]) && is_scalar($fieldValue)) {
            $fields[$fieldName] = (string) $fieldValue;
        }
    }
    return $fields;
}

function page_custom_front_matter_fields(array $page): array
{
    $reserved = array_fill_keys([
        'title', 'slug', 'status', 'description', 'include_in_nav', 'content', 'path',
        'feature_image', 'custom_fields', 'content_signature',
    ], true);
    $fields = [];
    foreach ($page as $fieldName => $fieldValue) {
        if (is_string($fieldName) && !isset($reserved[$fieldName]) && is_scalar($fieldValue)) {
            $fields[$fieldName] = (string) $fieldValue;
        }
    }
    return $fields;
}

function save_content_feature_image(
    string $editorType,
    string $slug,
    string $featureImage,
    ?string &$error = null
): bool {
    if ($editorType === 'post') {
        $post = get_post_by_slug($slug, true);
        if ($post === null) {
            $error = 'Post not found.';
            return false;
        }
        $post['layout_fields'] = post_custom_front_matter_fields($post);
        $post['feature_image'] = $featureImage;
        return save_post(
            $post,
            $slug,
            (string) ($post['date'] ?? ''),
            (string) ($post['status'] ?? 'draft'),
            $error
        );
    }

    if ($editorType === 'page') {
        $page = get_page_by_slug($slug, true);
        if ($page === null) {
            $error = 'Page not found.';
            return false;
        }
        $page['custom_fields'] = page_custom_front_matter_fields($page);
        $page['feature_image'] = $featureImage;
        return save_page(
            $page,
            $slug,
            (string) ($page['status'] ?? 'draft'),
            $error
        );
    }

    $error = 'Unknown content type.';
    return false;
}

function find_post_filepath_by_slug(string $slug): ?string
{
    return get_post_by_slug($slug, true)['path'] ?? null;
}

function published_content_slug_exists(string $slug): bool
{
    return pureblog_content_index_published_slug_exists($slug);
}

function delete_post_by_slug(string $slug): bool
{
    $deleted = pureblog_with_content_mutation_lock(
        static fn(): bool => delete_post_by_slug_locked($slug)
    );
    if ($deleted) {
        webmention_sender_content_deleted('post', $slug);
        social_content_deleted($slug);
        call_hook('on_post_deleted', [$slug]);
        personal_photo_gallery_notify('personal_photo_gallery_event_post_deleted', $slug);
    }
    return $deleted;
}

function delete_post_by_slug_locked(string $slug): bool
{
    $path = find_post_filepath_by_slug($slug);
    if ($path === null) {
        return false;
    }

    $imageDir = PUREBLOG_CONTENT_IMAGES_PATH . '/' . $slug;
    pureblog_content_index_prepare_mutation();
    $deleted = pureblog_stage_content_delete($path, $imageDir);
    if ($deleted) {
        pureblog_content_index_delete('post', $slug);
        get_all_posts(true, true);
        get_all_posts_meta(true, true);
        build_search_index();
        build_tag_index();
        cache_clear();
    }
    return $deleted;
}

function slug_in_use(string $slug, string $type, ?string $originalSlug = null): bool
{
    if ($type === 'post') {
        $postPath = find_post_filepath_by_slug($slug);
        if ($postPath !== null && ($originalSlug === null || $originalSlug !== $slug)) {
            return true;
        }
        if (get_page_by_slug($slug, true)) {
            return true;
        }
        return false;
    }

    if ($type === 'page') {
        $page = get_page_by_slug($slug, true);
        if ($page && ($originalSlug === null || $originalSlug !== $slug)) {
            return true;
        }
        if (find_post_filepath_by_slug($slug) !== null) {
            return true;
        }
        return false;
    }

    return false;
}

function save_post(array &$post, ?string $originalSlug = null, ?string $originalDate = null, ?string $originalStatus = null, ?string &$error = null): bool
{
    $saved = pureblog_with_content_mutation_lock(
        static function () use (&$post, $originalSlug, $originalDate, $originalStatus, &$error): bool {
            return save_post_locked($post, $originalSlug, $originalDate, $originalStatus, $error);
        }
    );
    if (!$saved) return false;
    $slug = (string) $post['slug'];
    if (($post['status'] ?? '') === 'published') {
        call_hook('on_post_updated', [$slug]);
        if ($originalStatus !== 'published') call_hook('on_post_published', [$slug]);
    }
    webmention_sender_content_saved('post', $post, $originalSlug, $originalStatus);
    social_content_saved($post, $originalSlug, $originalStatus);
    personal_photo_gallery_notify('personal_photo_gallery_event_post_saved', $post, $originalSlug, $originalStatus);
    return true;
}

function post_protocol_metadata_fields(): array
{
    return [
        'micropub_kind', 'micropub_content_format', 'micropub_photo', 'micropub_video',
        'micropub_audio', 'micropub_in_reply_to', 'micropub_like_of', 'micropub_repost_of',
        'micropub_bookmark_of', 'micropub_rsvp', 'micropub_syndication',
    ];
}

function save_post_locked(array &$post, ?string $originalSlug = null, ?string $originalDate = null, ?string $originalStatus = null, ?string &$error = null): bool
{
    $error = null;
    $title = trim($post['title'] ?? '');
    $slug = trim($post['slug'] ?? '');
    $date = trim($post['date'] ?? '');
    $status = trim($post['status'] ?? 'draft');
    $tags = $post['tags'] ?? [];
    $content = str_replace("\r", '', $post['content'] ?? '');
    $description = trim($post['description'] ?? '');
    if (($post['micropub_content_format'] ?? 'markdown') === 'markdown') {
        $content = plus_apply_media_alts_to_markdown($content, $title . "\n" . $description);
        $post['content'] = $content;
    }

    $slug = slugify($slug === '' ? $title : $slug);

    if ($slug !== '') {
        $baseSlug = $slug;
        $suffix = 2;
        while (slug_in_use($slug, 'post', $originalSlug)) {
            $slug = $baseSlug . '-' . $suffix;
            $suffix++;
        }
    }
    $post['slug'] = $slug;

    $renamedImageFolder = null;
    if ($originalSlug !== null && $originalSlug !== '' && $originalSlug !== $slug) {
        $oldImageFolder = PUREBLOG_BASE_PATH . '/content/images/' . $originalSlug;
        $newImageFolder = PUREBLOG_BASE_PATH . '/content/images/' . $slug;
        if (is_dir($oldImageFolder)) {
            if (file_exists($newImageFolder) || !rename($oldImageFolder, $newImageFolder)) {
                $error = 'Unable to move the post image folder.';
                return false;
            }
            $renamedImageFolder = [$newImageFolder, $oldImageFolder];
        }

        if (isset($post['content'])) {
            $post['content'] = str_replace(
                '/content/images/' . $originalSlug . '/',
                '/content/images/' . $slug . '/',
                $post['content']
            );
            $content = str_replace("\r", '', $post['content']);
        }

        if (isset($post['feature_image']) && $post['feature_image'] !== '') {
            $post['feature_image'] = str_replace(
                '/content/images/' . $originalSlug . '/',
                '/content/images/' . $slug . '/',
                $post['feature_image']
            );
        }
    }

    $config = load_config();

    if ($date === '') {
        $date = current_site_datetime_for_storage($config);
    }

    $datePrefix = format_datetime_for_display($date, $config, 'Y-m-d');
    if ($datePrefix === '') {
        $datePrefix = format_datetime_for_display(current_site_datetime_for_storage($config), $config, 'Y-m-d');
    }
    $filename = $datePrefix . '-' . $slug . '.md';
    $path = PUREBLOG_POSTS_PATH . '/' . $filename;

    $layout = trim($post['layout'] ?? '');
    $layoutFields = is_array($post['layout_fields'] ?? null) ? $post['layout_fields'] : [];

    $frontMatter = [
        'title' => $title,
        'slug' => $slug,
        'date' => $date,
        'status' => $status,
        'tags' => $tags,
        'description' => $description,
    ];

    if ($layout !== '') {
        $frontMatter['layout'] = $layout;
    }

    $featureImage = trim($post['feature_image'] ?? '');
    if ($featureImage !== '') {
        $frontMatter['feature_image'] = $featureImage;
    }
    if (!empty($post['social_announce'])) {
        $frontMatter['social_announce'] = 'true';
    }

    foreach (post_protocol_metadata_fields() as $fieldName) {
        if (isset($post[$fieldName]) && trim((string) $post[$fieldName]) !== '') {
            $frontMatter[$fieldName] = trim((string) $post[$fieldName]);
        }
    }

    foreach ($layoutFields as $fieldName => $fieldValue) {
        $fieldName = trim((string) $fieldName);
        if ($fieldName !== '') {
            $frontMatter[$fieldName] = trim((string) $fieldValue);
        }
    }

    $frontLines = _build_front_matter_lines($frontMatter);

    $body = implode("\n", $frontLines) . "\n\n" . ltrim($content) . "\n";

    if (!is_dir(PUREBLOG_POSTS_PATH)) {
        mkdir(PUREBLOG_POSTS_PATH, 0755, true);
    }

    $existingPath = null;
    $renameFrom = null;
    if ($originalSlug !== null && $originalSlug !== $slug) {
        $existingPath = find_post_filepath_by_slug($originalSlug);
    } elseif ($originalSlug !== null) {
        $actualPath = find_post_filepath_by_slug($originalSlug);
        if ($actualPath !== null && $actualPath !== $path) {
            $renameFrom = $actualPath;
        }
    }

    pureblog_content_index_prepare_mutation();
    if (!pureblog_atomic_write_file($path, $body)) {
        if ($renamedImageFolder !== null) {
            @rename($renamedImageFolder[0], $renamedImageFolder[1]);
        }
        $error = 'Unable to write post file.';
        return false;
    }

    $oldPath = $existingPath ?? $renameFrom;
    if ($oldPath && $oldPath !== $path) {
        if (!unlink($oldPath)) {
            @unlink($path);
            if ($renamedImageFolder !== null) {
                @rename($renamedImageFolder[0], $renamedImageFolder[1]);
            }
            $error = 'Post saved, but could not remove the old file. Check permissions.';
            return false;
        }
    }

    pureblog_content_index_upsert('post', $path, $oldPath !== null ? basename($oldPath) : null);
    get_all_posts(true, true);
    get_all_posts_meta(true, true);
    build_search_index();
    build_tag_index();
    cache_clear();

    return true;
}

/**
 * Convert relative URLs in feed content to absolute URLs.
 * Correctly handles installations in a sub-folder to prevent duplication.
 */
function absolutize_feed_html(string $html, string $baseUrl, string $postUrl = ''): string
{
    if (trim($html) === '') {
        return $html;
    }

    // Temporarily replace <pre>/<code> blocks so their contents are not modified.
    $placeholders = [];
    $html = preg_replace_callback(
        '/<(pre|code)[^>]*>.*?<\/\1>/si',
        function ($match) use (&$placeholders): string {
            $key = "\x00PH_" . count($placeholders) . "\x00";
            $placeholders[$key] = $match[0];
            return $key;
        },
        $html
    ) ?? $html;

    $parsed = parse_url($baseUrl);
    $basePath = rtrim((string) ($parsed['path'] ?? ''), '/');
    $scheme = $parsed['scheme'] ?? 'http';
    $host = $parsed['host'] ?? '';
    $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
    $domainUrl = $scheme . '://' . $host . $port;

    $html = preg_replace_callback(
        '/(href|src)="\/(?P<path>[^"]*)"/i',
        function ($matches) use ($baseUrl, $domainUrl, $basePath): string {
            $attribute = $matches[1];
            $path = $matches['path'];

            // If the path starts with the sub-folder/base path, prepend domainUrl.
            // Otherwise, prepend baseUrl.
            if ($basePath !== '' && (str_starts_with('/' . $path, $basePath . '/') || '/' . $path === $basePath)) {
                return $attribute . '="' . $domainUrl . '/' . $path . '"';
            }

            return $attribute . '="' . $baseUrl . '/' . $path . '"';
        },
        $html
    ) ?? $html;

    if ($postUrl !== '') {
        $html = preg_replace('/href="#/', 'href="' . $postUrl . '#', $html) ?? $html;
    }

    // Restore <pre>/<code> blocks.
    if ($placeholders !== []) {
        $html = str_replace(array_keys($placeholders), array_values($placeholders), $html);
    }

    return $html;
}

// ---------------------------------------------------------------------------
// Theme Management helpers
// ---------------------------------------------------------------------------

function normalize_theme_item(array $raw, string $source, string $filename = '', int $index = 0): ?array
{
    $name = trim((string) ($raw['name'] ?? ''));
    if ($name === '') {
        return null;
    }

    $id = $source === 'core'
        ? 'core:' . ($filename !== '' ? basename($filename, '.json') . ':' : '') . ($index > 0 ? $index . ':' : '') . slugify($name)
        : 'user:' . ($filename !== '' ? basename($filename, '.json') : slugify($name));

    $defaults = default_config()['theme'];

    $hasLight = isset($raw['light']) && is_array($raw['light']);
    $hasDark = isset($raw['dark']) && is_array($raw['dark']);

    if ($hasLight || $hasDark) {
        $light = [
            'bg'        => trim((string) ($raw['light']['bg'] ?? $raw['light']['background_color'] ?? $defaults['background_color'])),
            'text'      => trim((string) ($raw['light']['text'] ?? $raw['light']['text_color'] ?? $defaults['text_color'])),
            'accent'    => trim((string) ($raw['light']['accent'] ?? $raw['light']['accent_color'] ?? $defaults['accent_color'])),
            'border'    => trim((string) ($raw['light']['border'] ?? $raw['light']['border_color'] ?? $defaults['border_color'])),
            'accent_bg' => trim((string) ($raw['light']['accent_bg'] ?? $raw['light']['accent_bg_color'] ?? $defaults['accent_bg_color'])),
        ];
        $dark = [
            'bg'        => trim((string) ($raw['dark']['bg'] ?? $raw['dark']['background_color'] ?? $raw['dark']['background_color_dark'] ?? $defaults['background_color_dark'])),
            'text'      => trim((string) ($raw['dark']['text'] ?? $raw['dark']['text_color'] ?? $raw['dark']['text_color_dark'] ?? $defaults['text_color_dark'])),
            'accent'    => trim((string) ($raw['dark']['accent'] ?? $raw['dark']['accent_color'] ?? $raw['dark']['accent_color_dark'] ?? $defaults['accent_color_dark'])),
            'border'    => trim((string) ($raw['dark']['border'] ?? $raw['dark']['border_color'] ?? $raw['dark']['border_color_dark'] ?? $defaults['border_color_dark'])),
            'accent_bg' => trim((string) ($raw['dark']['accent_bg'] ?? $raw['dark']['accent_bg_color'] ?? $raw['dark']['accent_bg_color_dark'] ?? $defaults['accent_bg_color_dark'])),
        ];
    } else {
        $isDark = (isset($raw['mode']) && $raw['mode'] === 'dark') || str_contains(strtolower($name), 'dark');
        $palette = [
            'bg'        => trim((string) ($raw['bg'] ?? $raw['background_color'] ?? ($isDark ? $defaults['background_color_dark'] : $defaults['background_color']))),
            'text'      => trim((string) ($raw['text'] ?? $raw['text_color'] ?? ($isDark ? $defaults['text_color_dark'] : $defaults['text_color']))),
            'accent'    => trim((string) ($raw['accent'] ?? $raw['accent_color'] ?? ($isDark ? $defaults['accent_color_dark'] : $defaults['accent_color']))),
            'border'    => trim((string) ($raw['border'] ?? $raw['border_color'] ?? ($isDark ? $defaults['border_color_dark'] : $defaults['border_color']))),
            'accent_bg' => trim((string) ($raw['accent_bg'] ?? $raw['accent_bg_color'] ?? ($isDark ? $defaults['accent_bg_color_dark'] : $defaults['accent_bg_color']))),
        ];

        if ($isDark) {
            $hasLight = false;
            $hasDark = true;
            $light = [
                'bg'        => $defaults['background_color'],
                'text'      => $defaults['text_color'],
                'accent'    => $defaults['accent_color'],
                'border'    => $defaults['border_color'],
                'accent_bg' => $defaults['accent_bg_color'],
            ];
            $dark = $palette;
        } else {
            $hasLight = true;
            $hasDark = false;
            $light = $palette;
            $dark = [
                'bg'        => $defaults['background_color_dark'],
                'text'      => $defaults['text_color_dark'],
                'accent'    => $defaults['accent_color_dark'],
                'border'    => $defaults['border_color_dark'],
                'accent_bg' => $defaults['accent_bg_color_dark'],
            ];
        }
    }

    return [
        'id'        => $id,
        'name'      => $name,
        'source'    => $source,
        'filename'  => $filename,
        'is_custom' => $source === 'user',
        'has_light' => $hasLight,
        'has_dark'  => $hasDark,
        'light'     => $light,
        'dark'      => $dark,
    ];
}

function get_available_themes(): array
{
    $themes = [];

    if (is_dir(PUREBLOG_CORE_THEMES_PATH)) {
        $coreFiles = glob(PUREBLOG_CORE_THEMES_PATH . '/*.json') ?: [];
        sort($coreFiles);
        foreach ($coreFiles as $file) {
            $content = @file_get_contents($file);
            if (!$content) continue;
            $data = json_decode($content, true);
            if (!is_array($data)) continue;

            $filename = basename($file);
            if (isset($data['name'])) {
                $item = normalize_theme_item($data, 'core', $filename);
                if ($item) $themes[$item['id']] = $item;
            } else {
                foreach ($data as $idx => $rawItem) {
                    if (is_array($rawItem)) {
                        $item = normalize_theme_item($rawItem, 'core', $filename, $idx + 1);
                        if ($item) $themes[$item['id']] = $item;
                    }
                }
            }
        }
    }

    if (is_dir(PUREBLOG_THEMES_PATH)) {
        $userFiles = glob(PUREBLOG_THEMES_PATH . '/*.json') ?: [];
        sort($userFiles);
        foreach ($userFiles as $file) {
            $content = @file_get_contents($file);
            if (!$content) continue;
            $data = json_decode($content, true);
            if (!is_array($data)) continue;

            $filename = basename($file);
            if (isset($data['name'])) {
                $item = normalize_theme_item($data, 'user', $filename);
                if ($item) $themes[$item['id']] = $item;
            } else {
                foreach ($data as $idx => $rawItem) {
                    if (is_array($rawItem)) {
                        $item = normalize_theme_item($rawItem, 'user', $filename, $idx + 1);
                        if ($item) $themes[$item['id']] = $item;
                    }
                }
            }
        }
    }

    return array_values($themes);
}

function get_theme_by_id(string $id): ?array
{
    foreach (get_available_themes() as $theme) {
        if ($theme['id'] === $id) {
            return $theme;
        }
    }
    return null;
}

function apply_theme_to_config(array $themeData): bool
{
    $config = load_config();
    $hasLight = !empty($themeData['has_light']) || (!isset($themeData['has_light']) && !empty($themeData['light']));
    $hasDark  = !empty($themeData['has_dark'])  || (!isset($themeData['has_dark'])  && !empty($themeData['dark']));

    if ($hasLight) {
        $config['theme']['background_color'] = $themeData['light']['bg'] ?? '#FAFAFA';
        $config['theme']['text_color'] = $themeData['light']['text'] ?? '#212121';
        $config['theme']['accent_color'] = $themeData['light']['accent'] ?? '#0D47A1';
        $config['theme']['border_color'] = $themeData['light']['border'] ?? '#898EA4';
        $config['theme']['accent_bg_color'] = $themeData['light']['accent_bg'] ?? '#F5F7FF';
    }

    if ($hasDark) {
        $config['theme']['background_color_dark'] = $themeData['dark']['bg'] ?? '#212121';
        $config['theme']['text_color_dark'] = $themeData['dark']['text'] ?? '#DCDCDC';
        $config['theme']['accent_color_dark'] = $themeData['dark']['accent'] ?? '#FFB300';
        $config['theme']['border_color_dark'] = $themeData['dark']['border'] ?? '#555555';
        $config['theme']['accent_bg_color_dark'] = $themeData['dark']['accent_bg'] ?? '#2B2B2B';
    }

    $config['theme']['active_theme_name'] = $themeData['name'] ?? '';

    return save_config($config);
}

function save_theme_json(string $name, ?array $light, ?array $dark): array
{
    $name = trim($name);
    if ($name === '') {
        return ['ok' => false, 'error' => t('admin.settings.theme.error_theme_name')];
    }

    if ($light === null && $dark === null) {
        return ['ok' => false, 'error' => t('admin.settings.theme.error_theme_empty')];
    }

    $themeDir = PUREBLOG_THEMES_PATH;
    if (!is_dir($themeDir)) {
        if (!mkdir($themeDir, 0755, true) && !is_dir($themeDir)) {
            return ['ok' => false, 'error' => t('admin.settings.theme.error_theme_folder')];
        }
    }

    $slug = slugify($name);
    if ($slug === '') {
        $slug = 'theme-' . time();
    }
    $filename = $slug . '.json';
    $filePath = $themeDir . '/' . $filename;

    $defaults = default_config()['theme'];
    $cleanPalette = function (array $palette, bool $isDark) use ($defaults): array {
        $map = [
            'bg'        => $isDark ? $defaults['background_color_dark'] : $defaults['background_color'],
            'text'      => $isDark ? $defaults['text_color_dark'] : $defaults['text_color'],
            'accent'    => $isDark ? $defaults['accent_color_dark'] : $defaults['accent_color'],
            'border'    => $isDark ? $defaults['border_color_dark'] : $defaults['border_color'],
            'accent_bg' => $isDark ? $defaults['accent_bg_color_dark'] : $defaults['accent_bg_color'],
        ];
        $cleaned = [];
        foreach ($map as $key => $defaultVal) {
            $val = trim((string) ($palette[$key] ?? ''));
            if ($val === '') {
                $val = $defaultVal;
            } elseif (!str_starts_with($val, '#')) {
                $val = '#' . $val;
            }
            $cleaned[$key] = $val;
        }
        return $cleaned;
    };

    $themeData = ['name' => $name];
    if ($light !== null) {
        $themeData['light'] = $cleanPalette($light, false);
    }
    if ($dark !== null) {
        $themeData['dark'] = $cleanPalette($dark, true);
    }

    $json = json_encode($themeData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (file_put_contents($filePath, $json) === false) {
        return ['ok' => false, 'error' => t('admin.settings.theme.error_theme_save')];
    }

    return ['ok' => true, 'filename' => $filename, 'name' => $name];
}

function save_uploaded_theme(array $file): array
{
    if (empty($file['name']) || ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => t('admin.settings.theme.error_theme_upload')];
    }

    $content = @file_get_contents($file['tmp_name']);
    if (!$content) {
        return ['ok' => false, 'error' => t('admin.settings.theme.error_theme_invalid')];
    }

    $json = json_decode($content, true);
    if (!is_array($json)) {
        return ['ok' => false, 'error' => t('admin.settings.theme.error_theme_invalid')];
    }

    $themeDir = PUREBLOG_THEMES_PATH;
    if (!is_dir($themeDir)) {
        if (!mkdir($themeDir, 0755, true) && !is_dir($themeDir)) {
            return ['ok' => false, 'error' => t('admin.settings.theme.error_theme_folder')];
        }
    }

    $baseName = pathinfo((string) $file['name'], PATHINFO_FILENAME);
    $slug = slugify($baseName);
    if ($slug === '') {
        $slug = 'imported-theme-' . time();
    }
    $filename = $slug . '.json';
    $targetPath = $themeDir . '/' . $filename;

    if (file_put_contents($targetPath, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
        return ['ok' => false, 'error' => t('admin.settings.theme.error_theme_save')];
    }

    return ['ok' => true, 'filename' => $filename];
}

function delete_theme_file(string $filename): bool
{
    $cleanFilename = basename($filename);
    if ($cleanFilename === '' || !str_ends_with(strtolower($cleanFilename), '.json')) {
        return false;
    }

    $targetFile = PUREBLOG_THEMES_PATH . '/' . $cleanFilename;
    if (is_file($targetFile)) {
        return @unlink($targetFile);
    }
    return false;
}

