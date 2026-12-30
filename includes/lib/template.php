<?php

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Markdown rendering
// ---------------------------------------------------------------------------

function render_markdown(string $markdown, array $context = []): string
{
    $markdown = filter_content($markdown, $context);
    $parsedown = get_markdown_parser(!empty($context['safe_mode']));

    $html = $parsedown->text($markdown);
    $html = apply_filter('on_render_markdown', $html, $context);
    if (!empty($context['sanitize_html'])) {
        $html = micropub_sanitize_html($html);
    }
    $html = plus_enhance_media_html($html);
    $html = add_lazy_loading_to_images($html);

    return restore_private_use_emoji($html);
}

function post_is_note(array $post): bool
{
    return ($post['micropub_kind'] ?? '') === 'note';
}

function render_post_content(array $post): string
{
    $content = (string) ($post['content'] ?? '');
    $contentFormat = (string) ($post['micropub_content_format'] ?? '');
    if ($contentFormat === 'text') {
        $paragraphs = preg_split('/\n{2,}/', trim($content)) ?: [];
        $rendered = implode("\n", array_map(
            static fn(string $paragraph): string => '<p>' . nl2br(e($paragraph), false) . '</p>',
            $paragraphs
        ));
        return render_post_relationships($post) . $rendered;
    }
    $context = ['post_title' => (string) ($post['title'] ?? '')];
    if (in_array($contentFormat, ['html', 'markdown'], true)) {
        $context['safe_mode'] = $contentFormat === 'markdown';
        $context['sanitize_html'] = true;
    }
    return render_post_relationships($post) . render_markdown($content, $context);
}

function render_post_relationships(array $post): string
{
    $links = [];
    foreach ([
        'in_reply_to' => ['u-in-reply-to', t('frontend.in_reply_to')],
        'like_of' => ['u-like-of', t('frontend.like_of')],
        'repost_of' => ['u-repost-of', t('frontend.repost_of')],
        'bookmark_of' => ['u-bookmark-of', t('frontend.bookmark_of')],
    ] as $property => [$className, $label]) {
        $raw = (string) ($post['micropub_' . $property] ?? '');
        $values = $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($values)) {
            continue;
        }
        foreach ($values as $value) {
            $url = is_string($value) ? $value : (is_array($value) ? (string) ($value['value'] ?? '') : '');
            $parts = parse_url($url);
            if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
                continue;
            }
            $host = (string) ($parts['host'] ?? $url);
            $links[] = '<a class="' . $className . '" href="' . e($url) . '">' . e($label) . ' ' . e($host) . '</a>';
        }
    }
    $rsvpRaw = (string) ($post['micropub_rsvp'] ?? '');
    $rsvpValues = $rsvpRaw !== '' ? json_decode($rsvpRaw, true) : [];
    $rsvp = is_array($rsvpValues) && is_string($rsvpValues[0] ?? null) ? $rsvpValues[0] : '';
    if (in_array($rsvp, ['yes', 'no', 'maybe', 'interested'], true)) {
        $links[] = '<data class="p-rsvp" value="' . e($rsvp) . '">'
            . e(t('frontend.rsvp')) . ': ' . e(t('frontend.rsvp_' . $rsvp)) . '</data>';
    }
    return $links === [] ? '' : '<p class="post-relationships">' . implode('<br>', $links) . '</p>';
}

function render_post_media(array $post): string
{
    $html = [];
    foreach (['photo', 'video', 'audio'] as $type) {
        $raw = (string) ($post['micropub_' . $type] ?? '');
        $values = $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($values)) {
            continue;
        }
        foreach ($values as $value) {
            $url = is_string($value) ? $value : (is_array($value) ? (string) ($value['value'] ?? '') : '');
            $alt = is_array($value) ? (string) ($value['alt'] ?? '') : '';
            $parts = parse_url($url);
            if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
                continue;
            }
            if ($type === 'photo') {
                $html[] = '<figure><img loading="lazy" src="' . e($url) . '" alt="' . e($alt) . '"></figure>';
            } elseif ($type === 'video') {
                $html[] = '<video class="micropub-video" controls playsinline preload="metadata" src="' . e($url) . '"'
                    . ($alt !== '' ? ' aria-label="' . e($alt) . '"' : '') . '></video>';
            } else {
                $html[] = '<audio controls preload="metadata" src="' . e($url) . '"></audio>';
            }
        }
    }
    return plus_enhance_media_html(implode("\n", $html));
}

function restore_private_use_emoji(string $html): string
{
    if (!preg_match('/[\x{F000}-\x{F8FF}]/u', $html)) {
        return $html;
    }

    return preg_replace_callback('/[\x{F000}-\x{F8FF}]/u', static function (array $match): string {
        $codepoint = mb_ord($match[0], 'UTF-8');
        return mb_chr($codepoint + 0x10000, 'UTF-8');
    }, $html) ?? $html;
}

function add_lazy_loading_to_images(string $html): string
{
    return preg_replace_callback('/<img\s+([^>]+)>/i', function (array $matches): string {
        $attributes = $matches[1];
        if (preg_match('/\bloading\s*=/i', $attributes)) {
            return $matches[0];
        }
        return '<img loading="lazy" ' . $attributes . '>';
    }, $html) ?? $html;
}

function get_markdown_parser(bool $safeMode = false): object
{
    static $parsedown = [];
    $key = $safeMode ? 'safe' : 'trusted';
    if (isset($parsedown[$key])) {
        return $parsedown[$key];
    }

    require_once PUREBLOG_BASE_PATH . '/lib/Parsedown.php';
    if (is_file(PUREBLOG_BASE_PATH . '/lib/ParsedownExtra.php')) {
        require_once PUREBLOG_BASE_PATH . '/lib/ParsedownExtra.php';
        if (is_file(PUREBLOG_BASE_PATH . '/lib/ParsedownPureblog.php')) {
            require_once PUREBLOG_BASE_PATH . '/lib/ParsedownPureblog.php';
        }
    }

    if (class_exists('ParsedownPureblog')) {
        $parser = new ParsedownPureblog();
    } elseif (class_exists('ParsedownExtra')) {
        $parser = new ParsedownExtra();
    } else {
        $parser = new Parsedown();
    }
    $parser->setSafeMode($safeMode);
    $parsedown[$key] = $parser;

    return $parser;
}

// ---------------------------------------------------------------------------
// Liquid / data-loop templating
// ---------------------------------------------------------------------------

function load_yaml_list(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return [];
    }

    $items   = [];
    $current = null;

    // Block scalar state
    $blockKey    = null;
    $blockLines  = [];
    $blockIndent = null;
    $blockFold   = false;

    $flushBlock = function () use (&$current, &$blockKey, &$blockLines, &$blockIndent, &$blockFold): void {
        if ($blockKey === null || $current === null) {
            return;
        }
        // Remove trailing empty lines
        while (count($blockLines) > 0 && end($blockLines) === '') {
            array_pop($blockLines);
        }
        if ($blockFold) {
            $result = '';
            foreach ($blockLines as $bl) {
                if ($bl === '') {
                    $result = rtrim($result) . "\n\n";
                } else {
                    $result .= $bl . ' ';
                }
            }
            $current[$blockKey] = rtrim($result);
        } else {
            $current[$blockKey] = implode("\n", $blockLines);
        }
        $blockKey    = null;
        $blockLines  = [];
        $blockIndent = null;
        $blockFold   = false;
    };

    $parseLine = function (string $line) use (&$items, &$current, &$blockKey, &$blockLines, &$blockIndent, &$blockFold, $flushBlock): void {
        if ($line === '' || str_starts_with(ltrim($line), '#')) {
            return;
        }

        if (preg_match('/^\s*-\s*(.*)$/', $line, $matches)) {
            if ($current !== null) {
                $items[] = $current;
            }
            $current = [];
            $rest    = trim($matches[1]);
            if ($rest !== '' && strpos($rest, ':') !== false) {
                [$key, $value] = array_map('trim', explode(':', $rest, 2));
                $value = trim($value, "\"'");
                if ($value === '|' || $value === '>') {
                    $blockKey  = $key;
                    $blockFold = ($value === '>');
                } else {
                    $current[$key] = $value;
                }
            }
            return;
        }

        if ($current === null || strpos(ltrim($line), ':') === false) {
            return;
        }

        [$key, $value] = array_map('trim', explode(':', trim($line), 2));
        $value = trim($value, "\"'");
        if ($value === '|' || $value === '>') {
            $blockKey  = $key;
            $blockFold = ($value === '>');
        } else {
            $current[$key] = $value;
        }
    };

    foreach ($lines as $line) {
        $line = rtrim($line);

        if ($blockKey !== null) {
            // Blank lines are preserved within a block scalar
            if ($line === '') {
                $blockLines[] = '';
                continue;
            }

            $lineIndent = strlen($line) - strlen(ltrim($line));

            // First non-empty line sets the indentation level
            if ($blockIndent === null) {
                $blockIndent = $lineIndent;
            }

            if ($lineIndent >= $blockIndent) {
                $blockLines[] = substr($line, $blockIndent);
                continue;
            }

            // Less indented — end of block, process the triggering line normally
            $flushBlock();
        }

        $parseLine($line);
    }

    $flushBlock();

    if ($current !== null) {
        $items[] = $current;
    }

    return $items;
}

function render_markdown_fragment(string $markdown): string
{
    $parsedown = get_markdown_parser();
    return $parsedown->text($markdown);
}

function render_liquid_template_items(string $template, array $items): string
{
    $rendered = '';
    foreach ($items as $item) {
        $chunk = preg_replace_callback('/\{\%\s*if\s+site\.feed\s*\%\}(.*?)\{\%\s*endif\s*\%\}/s', function ($m) use ($item) {
            return !empty($item['feed']) ? $m[1] : '';
        }, $template);

        $chunk = preg_replace_callback('/\{\{\s*site\.([a-zA-Z0-9_]+)\s*\|\s*markdownify\s*\}\}/', function ($m) use ($item) {
            $value = $item[$m[1]] ?? '';
            return render_markdown_fragment($value);
        }, $chunk);

        $chunk = preg_replace_callback('/\{\{\s*site\.([a-zA-Z0-9_]+)\s*\}\}/', function ($m) use ($item) {
            $value = $item[$m[1]] ?? '';
            return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }, $chunk);

        $rendered .= $chunk;
    }

    return $rendered;
}

function render_any_data_loops(string $markdown): string
{
    $pattern = '/\{\%\s*for\s+site\s+in\s+site\.data\.([a-zA-Z0-9_-]+)\s*\%\}(.*?)\{\%\s*endfor\s*\%\}/s';

    return preg_replace_callback($pattern, function (array $matches): string {
        $dataName = $matches[1] ?? '';
        $template = $matches[2] ?? '';
        if ($dataName === '') {
            return '';
        }

        $dataFile = PUREBLOG_DATA_PATH . '/' . $dataName . '.yml';
        $items = load_yaml_list($dataFile);
        if (!$items) {
            return '';
        }

        return render_liquid_template_items($template, $items);
    }, $markdown) ?? $markdown;
}

function has_gallery_rendered(?bool $set = null): bool
{
    static $rendered = false;
    if ($set !== null) {
        $rendered = $set;
    }
    return $rendered;
}

function render_gallery_blocks(string $markdown): string
{
    $pattern = '/(?:^|\r?\n):::\s*gallery\s*\r?\n(.*?)\r?\n:::\s*(?:\r?\n|$)/s';

    return preg_replace_callback($pattern, function (array $matches): string {
        $blockContent = trim($matches[1]);
        if ($blockContent === '') {
            return '';
        }

        // Match each markdown image: ![alt](src "title") followed by optional non-image text (caption)
        $imgPattern = '/!\[(?P<alt>[^\]]*)\]\((?P<src>[^\)\s"]+)(?:\s+["\'](?P<title>[^"\']*)["\'])?\)(?P<caption>[^\r\n!]*\r?\n?(?:(?!\r?\n*!\[)[^\r\n]*\r?\n?)*)/u';

        if (!preg_match_all($imgPattern, $blockContent, $imgMatches, PREG_SET_ORDER)) {
            return $matches[0];
        }

        has_gallery_rendered(true);

        $html = "\n<div class=\"gallery\">\n";

        foreach ($imgMatches as $m) {
            $src = trim($m['src']);
            $alt = trim($m['alt']);
            $title = trim($m['title'] ?? '');

            $rawCaption = trim($m['caption'] ?? '');
            $caption = '';
            if ($rawCaption !== '') {
                $caption = trim(preg_replace('/^\s*[*_](.*?)[*_]\s*$/s', '$1', $rawCaption));
            } elseif ($title !== '') {
                $caption = $title;
            }

            $lightboxCaption = $caption !== '' ? $caption : $alt;

            $html .= '  <figure class="gallery-item">' . "\n";
            $html .= '    <a href="' . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" class="gallery-link" data-pb-lightbox';
            if ($lightboxCaption !== '') {
                $html .= ' data-caption="' . htmlspecialchars($lightboxCaption, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            }
            $html .= '>' . "\n";
            $html .= '      <img src="' . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" alt="' . htmlspecialchars($alt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" loading="lazy">' . "\n";
            $html .= '    </a>' . "\n";
            if ($caption !== '') {
                $html .= '    <figcaption class="gallery-caption">' . htmlspecialchars($caption, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</figcaption>' . "\n";
            }
            $html .= '  </figure>' . "\n";
        }

        $html .= "</div>\n";

        return "\n\n" . $html . "\n\n";
    }, $markdown) ?? $markdown;
}

function protect_fenced_code_blocks(string $markdown, array &$blocks): string
{
    $blocks = [];
    $index = 0;
    $patterns = [
        '/```[\s\S]*?```/',
        '/~~~[\s\S]*?~~~/',
    ];

    foreach ($patterns as $pattern) {
        $markdown = preg_replace_callback($pattern, function (array $matches) use (&$blocks, &$index): string {
            $token = '__PUREBLOG_CODE_BLOCK_' . $index . '__';
            $blocks[$token] = $matches[0];
            $index++;
            return $token;
        }, $markdown) ?? $markdown;
    }

    return $markdown;
}

function restore_fenced_code_blocks(string $markdown, array $blocks): string
{
    if (!$blocks) {
        return $markdown;
    }

    return strtr($markdown, $blocks);
}

function protect_inline_code_spans(string $markdown, array &$spans): string
{
    $spans = [];
    $index = 0;

    return preg_replace_callback('/`[^`\n]*`/', function (array $matches) use (&$spans, &$index): string {
        $token = '__PUREBLOG_INLINE_CODE_' . $index . '__';
        $spans[$token] = $matches[0];
        $index++;
        return $token;
    }, $markdown) ?? $markdown;
}

function restore_inline_code_spans(string $markdown, array $spans): string
{
    if (!$spans) {
        return $markdown;
    }

    return strtr($markdown, $spans);
}

function render_global_shortcodes(string $markdown, array $context = []): string
{
    static $siteEmail = null;
    if ($siteEmail === null) {
        $config = load_config();
        $siteEmail = trim((string) ($config['site_email'] ?? ''));
    }

    $postTitle = trim((string) ($context['post_title'] ?? ''));
    $pageTitle = trim((string) ($context['page_title'] ?? ''));
    $contentTitle = trim((string) ($context['content_title'] ?? ($postTitle !== '' ? $postTitle : $pageTitle)));

    $shortcodes = [
        'site_email' => $siteEmail,
        'site.email' => $siteEmail,
        'post_title' => $postTitle,
        'page_title' => $pageTitle,
        'content_title' => $contentTitle,
    ];

    return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/', function (array $matches) use ($shortcodes): string {
        $key = $matches[1];
        if (!array_key_exists($key, $shortcodes)) {
            return $matches[0];
        }

        return (string) $shortcodes[$key];
    }, $markdown) ?? $markdown;
}

function filter_content(string $markdown, array $context = []): string
{
    // Do not process loop syntax inside fenced code examples.
    $codeBlocks = [];
    $markdown = protect_fenced_code_blocks($markdown, $codeBlocks);
    $inlineCodeSpans = [];
    $markdown = protect_inline_code_spans($markdown, $inlineCodeSpans);

    $markdown = render_global_shortcodes($markdown, $context);
    $markdown = render_any_data_loops($markdown);
    $markdown = render_gallery_blocks($markdown);
    $markdown = apply_filter('on_filter_content', $markdown);

    $markdown = restore_inline_code_spans($markdown, $inlineCodeSpans);

    return restore_fenced_code_blocks($markdown, $codeBlocks);
}

function get_excerpt(string $markdown, int $length = 200): string
{
    $parts = explode('<!--more-->', $markdown, 2);
    $excerpt = $parts[0];
    if (mb_strlen($excerpt) > $length * 6) {
        $excerpt = mb_substr($excerpt, 0, $length * 6);
    }
    $excerpt = preg_replace('/```.*?```/s', ' ', $excerpt) ?? $excerpt;
    $excerpt = preg_replace('/`[^`]*`/', ' ', $excerpt) ?? $excerpt;
    $excerpt = preg_replace('/:::\s*gallery/i', ' ', $excerpt) ?? $excerpt;
    $excerpt = preg_replace('/:::/', ' ', $excerpt) ?? $excerpt;
    $excerpt = preg_replace('/!\[[^\]]*\]\([^)]+\)/', ' ', $excerpt) ?? $excerpt;
    $excerpt = preg_replace('/\[([^\]]*)\]\([^)]+\)/', '$1', $excerpt) ?? $excerpt;
    $excerpt = preg_replace('/^[ \t]*[-*>]+[ \t]*/m', ' ', $excerpt) ?? $excerpt; // list markers / blockquotes
    $excerpt = preg_replace('/^[ \t]*#{1,6}[ \t]+/m', ' ', $excerpt) ?? $excerpt;  // ATX headings
    $excerpt = preg_replace('/^[-*_]{2,}[ \t]*$/m', ' ', $excerpt) ?? $excerpt;    // setext headers / HR
    $excerpt = preg_replace('/[*_~]+/', '', $excerpt) ?? $excerpt;                  // inline emphasis
    $excerpt = strip_tags($excerpt);
    $excerpt = html_entity_decode($excerpt, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $excerpt = preg_replace('/\s+/', ' ', $excerpt) ?? $excerpt;
    $excerpt = trim($excerpt);

    if (mb_strlen($excerpt) > $length) {
        return rtrim(mb_substr($excerpt, 0, $length)) . '...';
    }

    return $excerpt;
}

function content_has_h1(string $content): bool
{
    if (trim($content) === '') {
        return false;
    }
    $cleaned = preg_replace('/```.*?```/s', '', $content) ?? $content;
    return (bool) preg_match('/(^|\n)(#\s+[^\n]+|[^\n]+\r?\n={3,}|<\s*h1(\s+[^>]*)?>)/i', $cleaned);
}

// ---------------------------------------------------------------------------
// Tag and layout helpers
// ---------------------------------------------------------------------------

function normalize_tag(string $tag): string
{
    $tag = trim($tag);
    if (function_exists('mb_strtolower')) {
        $tag = mb_strtolower($tag, 'UTF-8');
    } else {
        $tag = strtolower($tag);
    }

    // Transliterate common diacritics to ASCII equivalents
    $tag = strtr($tag, [
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a',
        'æ' => 'ae', 'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e',
        'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ø' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ý' => 'y',
        'ÿ' => 'y',
    ]);

    // Retain letters, numbers, emojis, pictographs, variation selectors, and joiners
    $tag = preg_replace('/[^\p{L}\p{N}\p{So}\p{M}\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{200D}\x{FE0E}\x{FE0F}\s_-]/u', '', $tag) ?? '';
    $tag = preg_replace('/[\s_-]+/u', '-', $tag) ?? '';

    return trim($tag, '-');
}

function render_tag_links(array $tags): string
{
    $tags = array_values(array_filter(array_map('trim', $tags)));
    if (!$tags) {
        return '';
    }

    $links = [];
    foreach ($tags as $tag) {
        $slug = normalize_tag($tag);
        $links[] = '<a href="' . base_path() . '/tag/' . e($slug) . '">' . e($tag) . '</a>';
    }

    return implode(', ', $links);
}

function render_layout_partial(string $name, array $context = []): string
{
    $partialPath = resolve_template_file($name, PUREBLOG_BASE_PATH . '/content/includes', PUREBLOG_BASE_PATH . '/includes');
    if ($partialPath === null) {
        return '';
    }

    extract($context, EXTR_SKIP);

    ob_start();
    include $partialPath;
    $output = (string) ob_get_clean();
    $output = render_global_shortcodes($output, $context);
    return render_any_data_loops($output);
}

function resolve_template_file(string $name, string $userDir, string $coreDir): ?string
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }

    $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '', $name) ?? '';
    if ($safeName !== $name) {
        return null;
    }

    if (pureblog_local_php_extensions_enabled()) {
        $userPath = rtrim($userDir, '/') . '/' . $safeName . '.php';
        if (is_file($userPath)) {
            return $userPath;
        }
    }

    $corePath = rtrim($coreDir, '/') . '/' . $safeName . '.php';
    if (is_file($corePath)) {
        return $corePath;
    }

    return null;
}

function parse_custom_nav(string $raw): array
{
    $items = [];
    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, '|')) {
            continue;
        }
        [$label, $url] = array_map('trim', explode('|', $line, 2));
        if ($label === '' || $url === '') {
            continue;
        }
        $items[] = ['label' => $label, 'url' => $url];
    }
    return $items;
}

/**
 * @return list<array{path:string,target:string}>
 */
function parse_custom_routes(string $raw): array
{
    $items = [];
    $seen = [];
    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '|')) {
            continue;
        }

        [$path, $target] = array_map('trim', explode('|', $line, 2));
        if ($path === '' || $target === '') {
            continue;
        }

        if ($path[0] !== '/') {
            $path = '/' . $path;
        }

        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        if (
            ($path !== '/' && !preg_match('#^/[a-zA-Z0-9/_-]+$#', $path))
            || str_contains($path, '//')
            || str_contains($path, '..')
        ) {
            continue;
        }

        if (isset($seen[$path])) {
            continue;
        }
        $seen[$path] = true;

        $items[] = [
            'path' => $path,
            'target' => $target,
        ];
    }

    return $items;
}

function resolve_custom_route_template(string $target): ?string
{
    if (!pureblog_local_php_extensions_enabled()) {
        return null;
    }

    $target = str_replace('\\', '/', trim($target));
    if ($target === '') {
        return null;
    }

    $targetPath = $target;
    if (!str_starts_with($targetPath, '/')) {
        $targetPath = '/content/includes/' . ltrim($targetPath, '/');
    }

    if (!str_starts_with($targetPath, '/content/includes/')) {
        return null;
    }

    if (!str_ends_with(strtolower($targetPath), '.php')) {
        return null;
    }

    $fullPath = PUREBLOG_BASE_PATH . $targetPath;
    $resolvedPath = realpath($fullPath);
    $allowedRoot = realpath(PUREBLOG_BASE_PATH . '/content/includes');

    if ($resolvedPath === false || $allowedRoot === false) {
        return null;
    }

    if (!str_starts_with($resolvedPath, $allowedRoot . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return is_file($resolvedPath) ? $resolvedPath : null;
}

// ---------------------------------------------------------------------------
// Search and tag indexes
// ---------------------------------------------------------------------------

function filter_posts_by_query(array $posts, string $query): array
{
    $query = trim($query);
    if ($query === '') {
        return $posts;
    }

    // Split into individual words so multi-word queries match posts containing all terms
    $words = preg_split('/\s+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY);
    if (empty($words)) {
        return $posts;
    }

    return array_values(array_filter($posts, function (array $post) use ($words): bool {
        $raw = implode(' ', [
            (string) ($post['title'] ?? ''),
            (string) ($post['description'] ?? ''),
            (string) ($post['excerpt'] ?? ''),
            implode(' ', $post['tags'] ?? []),
        ]);
        // Strip emoji and other non-letter/digit/punctuation characters so they
        // don't prevent matches (e.g. a title like "📚 Flybot" still matches "flybot")
        $haystack = mb_strtolower((string) preg_replace('/[^\p{L}\p{N}\p{P}\s]/u', ' ', $raw));
        foreach ($words as $word) {
            if (mb_strpos($haystack, $word) === false) {
                return false;
            }
        }
        return true;
    }));
}

function build_search_index(): bool
{
    $config = load_config();
    $excerptLength = (int) ($config['search_excerpt_length'] ?? 2500);
    $includePages = (bool) ($config['search_include_pages'] ?? true);
    $posts = get_all_posts(false, true);
    get_all_posts_meta(false, true);
    $index = array_map(function (array $post) use ($excerptLength): array {
        $content = (string) ($post['content'] ?? '');
        $excerpt = $excerptLength === 0 ? $content : get_excerpt($content, $excerptLength);
        return [
            'title' => (string) ($post['title'] ?? ''),
            'slug' => (string) ($post['slug'] ?? ''),
            'date' => (string) ($post['date'] ?? ''),
            'tags' => $post['tags'] ?? [],
            'description' => (string) ($post['description'] ?? ''),
            'excerpt' => $excerpt,
            'is_page' => false,
        ];
    }, $posts);

    if ($includePages) {
        $pages = get_all_pages(false, true);
        $pageIndex = array_map(function (array $page) use ($excerptLength): array {
            $content = (string) ($page['content'] ?? '');
            $excerpt = $excerptLength === 0 ? $content : get_excerpt($content, $excerptLength);
            return [
                'title' => (string) ($page['title'] ?? ''),
                'slug' => (string) ($page['slug'] ?? ''),
                'date' => '',
                'tags' => [],
                'description' => (string) ($page['description'] ?? ''),
                'excerpt' => $excerpt,
                'is_page' => true,
            ];
        }, $pages);
        $index = array_merge($index, $pageIndex);
    }

    $json = json_encode($index, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    return pureblog_atomic_write_file(PUREBLOG_SEARCH_INDEX_PATH, $json);
}

function build_tag_index(): bool
{
    $posts = get_all_posts(false, true);
    $index = [];
    foreach ($posts as $post) {
        $slug = (string) ($post['slug'] ?? '');
        if ($slug === '') {
            continue;
        }
        foreach ($post['tags'] ?? [] as $tag) {
            $tag = trim((string) $tag);
            $tagSlug = normalize_tag($tag);
            if ($tagSlug === '') {
                continue;
            }
            if (!isset($index[$tagSlug])) {
                $index[$tagSlug] = ['name' => $tag, 'posts' => []];
            }
            $index[$tagSlug]['posts'][] = $slug;
        }
    }

    $json = json_encode($index, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    return pureblog_atomic_write_file(PUREBLOG_TAG_INDEX_PATH, $json);
}

function load_tag_index(): ?array
{
    if (!is_file(PUREBLOG_TAG_INDEX_PATH)) {
        return null;
    }

    $raw = file_get_contents(PUREBLOG_TAG_INDEX_PATH);
    if ($raw === false) {
        return null;
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function load_search_index(): ?array
{
    if (!is_file(PUREBLOG_SEARCH_INDEX_PATH)) {
        return null;
    }

    $raw = file_get_contents(PUREBLOG_SEARCH_INDEX_PATH);
    if ($raw === false) {
        return null;
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

// ---------------------------------------------------------------------------
// Pagination and layout rendering
// ---------------------------------------------------------------------------

function paginate_posts(array $posts, int $perPage, int $currentPage): array
{
    $perPage = max(1, $perPage);
    $currentPage = max(1, $currentPage);
    $totalPosts = count($posts);
    $totalPages = $totalPosts > 0 ? (int) ceil($totalPosts / $perPage) : 1;
    $offset = ($currentPage - 1) * $perPage;
    $pagedPosts = array_slice($posts, $offset, $perPage);

    return [
        'posts' => $pagedPosts,
        'totalPosts' => $totalPosts,
        'totalPages' => $totalPages,
        'currentPage' => $currentPage,
    ];
}

function get_layouts(): array
{
    if (!pureblog_local_php_extensions_enabled()) {
        return [];
    }

    $dir = PUREBLOG_BASE_PATH . '/content/layouts';
    if (!is_dir($dir)) {
        return [];
    }
    $files = glob($dir . '/*.php') ?: [];
    $layouts = [];
    foreach ($files as $file) {
        $name = basename($file, '.php');
        $jsonFile = $dir . '/' . $name . '.json';
        $fields = [];
        $label = $name;
        if (is_file($jsonFile)) {
            $json = @file_get_contents($jsonFile);
            if ($json !== false) {
                $decoded = json_decode($json, true);
                if (is_array($decoded)) {
                    $label = trim((string) ($decoded['label'] ?? $name));
                    if ($label === '') {
                        $label = $name;
                    }
                    $fields = is_array($decoded['fields'] ?? null) ? $decoded['fields'] : [];
                }
            }
        }
        $layouts[] = ['name' => $name, 'label' => $label, 'fields' => $fields];
    }
    return $layouts;
}

function layout_context(?array $post = null, ?array $config = null, ?array $adjacentPosts = null): array
{
    static $ctx = ['post' => [], 'config' => [], 'adjacentPosts' => []];
    if ($post !== null) {
        $ctx = ['post' => $post, 'config' => $config ?? [], 'adjacentPosts' => $adjacentPosts ?? []];
    }
    return $ctx;
}

function render_post_navigation(): string
{
    $ctx = layout_context();
    return render_layout_partial('post-meta', [
        'post'          => $ctx['post'],
        'config'        => $ctx['config'],
        'previous_post' => $ctx['adjacentPosts']['previous'] ?? null,
        'next_post'     => $ctx['adjacentPosts']['next'] ?? null,
    ]);
}

function render_layout_file(string $file, array $post, array $config, array $adjacentPosts): void
{
    if (!pureblog_local_php_extensions_enabled()) {
        throw new RuntimeException('Local PHP layouts are disabled.');
    }
    layout_context($post, $config, $adjacentPosts);
    include $file;
}
