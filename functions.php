<?php

declare(strict_types=1);

// PHP 7.4 polyfills for functions added in PHP 8.0.
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool
    {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

const PUREBLOG_BASE_PATH = __DIR__;
const PUREBLOG_VERSION_FILE = PUREBLOG_BASE_PATH . '/VERSION';
const PUREBLOG_CONFIG_PATH = PUREBLOG_BASE_PATH . '/config/config.php';
const PUREBLOG_POSTS_PATH = PUREBLOG_BASE_PATH . '/content/posts';
const PUREBLOG_PAGES_PATH = PUREBLOG_BASE_PATH . '/content/pages';
const PUREBLOG_SEARCH_INDEX_PATH = PUREBLOG_BASE_PATH . '/content/search-index.json';
const PUREBLOG_TAG_INDEX_PATH = PUREBLOG_BASE_PATH . '/content/tag-index.json';
const PUREBLOG_DATA_PATH = PUREBLOG_BASE_PATH . '/data';
const PUREBLOG_CONTENT_IMAGES_PATH = PUREBLOG_BASE_PATH . '/content/images';
if (!defined('PUREBLOG_MEDIA_PATH')) {
    define('PUREBLOG_MEDIA_PATH', PUREBLOG_BASE_PATH . '/content/media');
}
const PUREBLOG_CONTENT_CSS_PATH = PUREBLOG_BASE_PATH . '/content/css';
const PUREBLOG_HOOKS_PATH = PUREBLOG_BASE_PATH . '/config/hooks.php';
const PUREBLOG_CACHE_PATH = PUREBLOG_BASE_PATH . '/cache';
const PUREBLOG_THEMES_PATH = PUREBLOG_BASE_PATH . '/content/themes';
const PUREBLOG_CORE_THEMES_PATH = PUREBLOG_BASE_PATH . '/includes/themes';

if (!defined('PUREBLOG_PLUS_DATA_PATH')) {
    define('PUREBLOG_PLUS_DATA_PATH', PUREBLOG_DATA_PATH . '/plus');
}

function detect_pureblog_version(): string
{
    if (!is_file(PUREBLOG_VERSION_FILE)) {
        return 'unknown';
    }

    $raw = @file_get_contents(PUREBLOG_VERSION_FILE);
    if (!is_string($raw)) {
        return 'unknown';
    }

    $version = trim($raw);
    return $version !== '' ? $version : 'unknown';
}

if (!defined('PUREBLOG_VERSION')) {
    define('PUREBLOG_VERSION', detect_pureblog_version());
}

function default_config(): array
{
    return [
        'site_title' => 'My Blog',
        'site_tagline' => '',
        'site_description' => '',
        'site_email' => '',
        'custom_nav' => '',
        'custom_nav_only' => false,
        'custom_routes' => '',
        'head_inject_page' => '',
        'head_inject_post' => '',
        'footer_inject_page' => '',
        'footer_inject_post' => '',
        'posts_per_page' => 20,
        'search_excerpt_length' => 2500,
        'search_include_pages' => true,
        'homepage_slug' => '',
        'blog_page_slug' => '',
        'search_page_slug' => 'search',
        'search_page_notified' => false,

        'base_url' => '',
        'trusted_proxies' => [],
        'language' => 'en',
        'timezone' => date_default_timezone_get(),
        'date_format' => 'F j, Y',
        'admin_username' => '',
        'admin_password_hash' => '',
        'mfa_enabled' => false,
        'mfa_secret' => '',
        'mfa_backup_codes' => [],
        'cache' => [
            'enabled' => true,
            'rss_ttl' => 3600,
        ],
        'theme' => [
            'color_mode' => 'auto',
            'font_stack' => 'sans',
            'admin_font_stack' => 'mono',
            'admin_color_mode' => 'auto',
            'background_color' => '#FAFAFA',
            'text_color' => '#212121',
            'accent_color' => '#0D47A1',
            'border_color' => '#898EA4',
            'accent_bg_color' => '#F5F7FF',
            'background_color_dark' => '#212121',
            'text_color_dark' => '#DCDCDC',
            'accent_color_dark' => '#FFB300',
            'border_color_dark' => '#555',
            'accent_bg_color_dark' => '#2B2B2B',
            'post_list_layout' => 'excerpt',
        ],
        'assets' => [
            'favicon' => '',
            'apple_touch_icon' => '',
            'og_image' => '',
            'og_image_preferred' => 'banner',
            'sidebar_logo' => '',
        ],
        'media' => [
            'gallery' => false,
            'choices' => [
                'media.storage' => 'local-media',
                'media.alt_suggestion' => '',
                'media.photo_classification' => '',
            ],
            'settings' => [],
        ],
    ];
}

function load_config(bool $reload = false): array
{
    static $cfg = null;
    if ($cfg !== null && !$reload) {
        return $cfg;
    }

    if (!file_exists(PUREBLOG_CONFIG_PATH)) {
        return $cfg = default_config();
    }

    $config = require PUREBLOG_CONFIG_PATH;
    if (!is_array($config)) {
        return $cfg = default_config();
    }

    // Import pre-.12 settings on read, without writing during a request.
    if (!isset($config['media']) && isset($config['plugins'])) {
        $legacy = $config['plugins'];
        $enabled = (array) ($legacy['enabled'] ?? []);
        $choices = (array) ($legacy['providers'] ?? []);
        foreach ($choices as $purpose => $value) {
            if ($value !== '' && $value !== 'local-media' && !in_array($value, $enabled, true)) {
                $choices[$purpose] = 'disabled';
            }
        }
        $config['media'] = [
            'gallery' => in_array('personal-photo-gallery', $enabled, true),
            'choices' => $choices,
            'settings' => $legacy['settings'] ?? [],
        ];
    }
    unset($config['plugins']);
    return $cfg = array_replace_recursive(default_config(), $config);
}

function pureblog_local_php_extensions_enabled(): bool
{
    return getenv('PUREBLOG_DISABLE_LOCAL_PHP') !== '1';
}

function pureblog_runtime_hooks_path(): ?string
{
    $configured = getenv('PUREBLOG_RUNTIME_HOOKS_PATH');
    if ($configured === false || trim($configured) === '') {
        return null;
    }

    $resolved = realpath($configured);
    if ($resolved === false || !is_file($resolved)) {
        throw new RuntimeException('The configured Pure Blog runtime hooks file is unavailable.');
    }

    return $resolved;
}

function load_hooks(): void
{
    if (!pureblog_local_php_extensions_enabled()) {
        return;
    }
    if (is_file(PUREBLOG_HOOKS_PATH)) {
        require_once PUREBLOG_HOOKS_PATH;
    }
}

require __DIR__ . '/includes/lib/i18n.php';
require __DIR__ . '/includes/lib/content.php';
require __DIR__ . '/includes/lib/auth.php';
require __DIR__ . '/includes/lib/totp.php';
require __DIR__ . '/includes/lib/qrcode.php';
require __DIR__ . '/includes/lib/template.php';
require __DIR__ . '/includes/lib/cache.php';
require __DIR__ . '/includes/plus/runtime.php';


$_runtimeHooks = pureblog_runtime_hooks_path();
if ($_runtimeHooks !== null) {
    require $_runtimeHooks;
} elseif (pureblog_local_php_extensions_enabled()) {
    $_userFunctions = PUREBLOG_BASE_PATH . '/content/functions.php';
    if (is_file($_userFunctions)) {
        require $_userFunctions;
    }
    unset($_userFunctions);
}
unset($_runtimeHooks);
