<?php

declare(strict_types=1);

require dirname(__DIR__) . '/functions.php';

function upstream_396_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$excerpt = get_excerpt('Spacing&nbsp;stays &mdash; readable.');
upstream_396_assert(!str_contains($excerpt, '&nbsp;'), 'The non-breaking-space entity remained visible in the excerpt.');
upstream_396_assert(str_contains($excerpt, '—'), 'The em-dash entity remained visible in the excerpt.');

$thumbnailFolder = PUREBLOG_CONTENT_IMAGES_PATH . '/upstream-394-test';
$thumbnailSource = $thumbnailFolder . '/sample.gif';
if (class_exists('Imagick') || extension_loaded('gd')) {
    if (!is_dir($thumbnailFolder) && !mkdir($thumbnailFolder, 0755, true)) {
        throw new RuntimeException('Thumbnail fixture directory could not be created.');
    }
    file_put_contents(
        $thumbnailSource,
        base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', true) . str_repeat('padding', 2048)
    );
    try {
        $thumbnailUrl = get_image_thumb_url('upstream-394-test', 'sample.gif');
        upstream_396_assert(
            str_contains($thumbnailUrl, '/admin/thumb.php?slug=upstream-394-test&file=sample.gif'),
            'Missing thumbnails are not deferred to the authenticated thumbnail endpoint.'
        );
        upstream_396_assert(!is_file($thumbnailFolder . '/thumbs/sample.gif'), 'Listing an image generated its thumbnail synchronously.');
        upstream_396_assert(
            generate_image_thumbnail($thumbnailSource, $thumbnailFolder . '/thumbs/sample.gif'),
            'The deferred thumbnail request could not create a thumbnail.'
        );
        upstream_396_assert(is_file($thumbnailFolder . '/thumbs/sample.gif'), 'The generated thumbnail was not atomically published.');
        upstream_396_assert(
            filesize($thumbnailFolder . '/thumbs/sample.gif') < filesize($thumbnailSource),
            'A small GIF was copied wholesale instead of being reduced to a single preview frame.'
        );
        upstream_396_assert(
            glob($thumbnailFolder . '/thumbs/sample.gif.*.tmp.*') === [],
            'Thumbnail generation left a temporary artifact behind.'
        );
    } finally {
        @unlink($thumbnailSource);
        @unlink($thumbnailFolder . '/thumbs/sample.gif');
        @rmdir($thumbnailFolder . '/thumbs');
        @rmdir($thumbnailFolder);
    }
}

upstream_396_assert(!is_file(dirname(__DIR__) . '/api.php'), 'The unreviewed generic REST API was included.');
upstream_396_assert(!function_exists('check_and_run_auto_update'), 'Automatic upstream updates were included.');
upstream_396_assert(!is_file(dirname(__DIR__) . '/setup.php'), 'The retired public setup wizard was included.');
upstream_396_assert(!is_file(dirname(__DIR__) . '/bin/setup-token.php'), 'The retired web-setup token command was included.');
upstream_396_assert(!is_file(dirname(__DIR__) . '/upgrade-notice.json'), 'Retired updater metadata was included.');
upstream_396_assert(!function_exists('create_site_backup_zip'), 'The browser backup archive path was included.');
upstream_396_assert(!array_key_exists('community', default_config()), 'The retired PureComments configuration was included.');
$postMeta = file_get_contents(dirname(__DIR__) . '/includes/post-meta.php');
upstream_396_assert(is_string($postMeta) && !str_contains($postMeta, 'PureComments') && !str_contains($postMeta, 'purecomments'), 'The PureComments embed was included.');

$version = trim((string) file_get_contents(dirname(__DIR__) . '/VERSION'));
upstream_396_assert($version === '3.9.6-plus.11', 'The Plus source identity does not name the integrated upstream baseline.');

$indexSource = (string) file_get_contents(dirname(__DIR__) . '/index.php');
upstream_396_assert(str_contains($indexSource, 'cache_page_request_key($requestPathWithSlash, $_GET)'), 'Public page cache keys are not canonicalized by the bounded query contract.');
upstream_396_assert(str_contains($indexSource, 'if (!$tagPosts) {'), 'Empty tag archives do not return a missing response.');
upstream_396_assert(!str_contains($indexSource, "require __DIR__ . '/api.php'"), 'The upstream generic API route was restored.');

$ogImageSource = (string) file_get_contents(dirname(__DIR__) . '/og-image.php');
upstream_396_assert(str_contains($ogImageSource, '!in_array($type, [\'\', \'home\', \'post\', \'page\'], true)'), 'Open Graph image types are not allowlisted.');
upstream_396_assert(str_contains($ogImageSource, 'mb_strlen($slug) > 200'), 'Open Graph image slugs are not length-bounded.');
upstream_396_assert(str_contains($ogImageSource, "cache_policy('og')"), 'Open Graph image caching is not capacity-bounded.');
upstream_396_assert(!str_contains($ogImageSource, 'writeImage($cacheFile)'), 'Open Graph images bypass atomic cache storage.');

foreach (['page.php', 'post.php'] as $publicTemplate) {
    $templateSource = (string) file_get_contents(dirname(__DIR__) . '/' . $publicTemplate);
    upstream_396_assert(
        str_contains($templateSource, '$_COOKIE[session_name()]')
            && str_contains($templateSource, '$_COOKIE[get_remember_me_cookie_name()]'),
        $publicTemplate . ' still starts an anonymous public session.'
    );
}

$adminLoginSource = (string) file_get_contents(dirname(__DIR__) . '/admin/index.php');
upstream_396_assert(str_contains($adminLoginSource, '$clientIp = request_client_ip();'), 'The configurable trusted-proxy resolver was replaced.');
upstream_396_assert(!str_contains($adminLoginSource, '$clientIp = get_client_ip();'), 'The hard-coded Cloudflare resolver was restored.');

echo "upstream 3.9.6 integration tests: PASS\n";
