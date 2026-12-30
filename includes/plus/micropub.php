<?php

declare(strict_types=1);

final class MicropubProtocolException extends RuntimeException
{
    public function __construct(
        public readonly string $micropubError,
        string $message,
        public readonly int $httpStatus = 400,
        public readonly ?string $requiredScope = null
    ) {
        parent::__construct($message);
    }
}

function micropub_endpoint_url(): string
{
    return indieauth_endpoint_url('micropub/index.php');
}

function micropub_media_endpoint_url(): string
{
    return indieauth_endpoint_url('micropub/media.php');
}

function micropub_send_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function micropub_send_error(MicropubProtocolException $error): never
{
    $payload = ['error' => $error->micropubError, 'error_description' => $error->getMessage()];
    if ($error->requiredScope !== null) {
        $payload['scope'] = $error->requiredScope;
    }
    micropub_send_json($payload, $error->httpStatus);
}

function micropub_require_token(?string $requiredScope = null): array
{
    $token = indieauth_bearer_token();
    if ($token === '') {
        throw new MicropubProtocolException('unauthorized', 'A bearer token is required.', 401);
    }
    $record = indieauth_verify_access_token($token);
    if ($record === null) {
        throw new MicropubProtocolException('unauthorized', 'The bearer token is invalid or revoked.', 401);
    }
    if ($requiredScope !== null && !in_array($requiredScope, (array) $record['scope'], true)) {
        throw new MicropubProtocolException('insufficient_scope', 'The token does not grant the required scope.', 401, $requiredScope);
    }
    return $record;
}

function micropub_require_any_scope(array $requiredScopes): array
{
    $record = micropub_require_token();
    foreach ($requiredScopes as $scope) {
        if (is_string($scope) && in_array($scope, (array) $record['scope'], true)) {
            return $record;
        }
    }
    throw new MicropubProtocolException(
        'insufficient_scope',
        'The token does not grant a required scope.',
        401,
        (string) ($requiredScopes[0] ?? '')
    );
}

function micropub_normalize_properties(array $properties): array
{
    $normalized = [];
    foreach ($properties as $name => $values) {
        if (!is_string($name) || preg_match('/^[a-z][a-z0-9-]*$/', $name) !== 1 || str_starts_with($name, 'mp-')) {
            continue;
        }
        $normalized[$name] = is_array($values) ? array_values($values) : [$values];
    }
    return $normalized;
}

function micropub_parse_create(array $input, bool $json): array
{
    if ($json) {
        $types = (array) ($input['type'] ?? ['h-entry']);
        if (!in_array('h-entry', $types, true) || !is_array($input['properties'] ?? null)) {
            throw new MicropubProtocolException('invalid_request', 'Only h-entry objects are supported.');
        }
        $commands = $input;
        foreach ($input['properties'] as $name => $values) {
            if (!is_array($values)) {
                throw new MicropubProtocolException('invalid_request', 'JSON property values must be arrays.');
            }
            if (is_string($name) && str_starts_with($name, 'mp-')) {
                $commands[$name] = $values[0] ?? '';
            }
        }
        return [micropub_normalize_properties($input['properties']), $commands];
    }
    $type = trim((string) ($input['h'] ?? 'entry'));
    if ($type !== 'entry') {
        throw new MicropubProtocolException('invalid_request', 'Only h-entry objects are supported.');
    }
    $properties = $input;
    foreach (['h', 'access_token', 'action', 'url'] as $reserved) {
        unset($properties[$reserved]);
    }
    foreach (array_keys($properties) as $name) {
        if (str_starts_with((string) $name, 'mp-')) {
            unset($properties[$name]);
        }
    }
    return [micropub_normalize_properties($properties), $input];
}

function micropub_first_string(array $properties, string $name): string
{
    foreach ((array) ($properties[$name] ?? []) as $value) {
        if (is_string($value)) {
            return trim($value);
        }
    }
    return '';
}

function micropub_string_values(array $properties, string $name): array
{
    return array_values(array_filter((array) ($properties[$name] ?? []), 'is_string'));
}

function micropub_sanitize_url_attribute(string $value, bool $allowMailto = false, bool $allowFragment = false): ?string
{
    $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($value === '') {
        return null;
    }
    if (preg_match('/[\x00-\x1F\x7F]/u', $value)) {
        return null;
    }
    $compact = preg_replace('/\s+/u', '', $value) ?? $value;
    if ($allowFragment && str_starts_with($compact, '#')) {
        return preg_match('/^#[A-Za-z0-9._:-]{1,200}$/', $compact) ? $compact : null;
    }
    if (str_starts_with($compact, '//')) {
        return null;
    }
    $parts = parse_url($compact);
    if ($parts === false) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $allowedSchemes = $allowMailto ? ['http', 'https', 'mailto'] : ['http', 'https'];
    if ($scheme !== '' && !in_array($scheme, $allowedSchemes, true)) {
        return null;
    }
    if ($scheme === '' && preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $compact)) {
        return null;
    }
    return $value;
}

function micropub_sanitize_html(string $html): string
{
    if ($html === '') {
        return '';
    }
    if (!class_exists(DOMDocument::class)) {
        return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    $allowedTags = array_fill_keys([
        'a', 'audio', 'b', 'blockquote', 'br', 'code', 'del', 'div', 'em', 'figcaption',
        'figure', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'ins', 'li',
        'ol', 'p', 'pre', 's', 'source', 'span', 'strong', 'table', 'tbody', 'td', 'th',
        'thead', 'time', 'tr', 'u', 'ul', 'video',
    ], true);
    $discardTags = array_fill_keys([
        'base', 'button', 'canvas', 'embed', 'form', 'iframe', 'input', 'link', 'math',
        'meta', 'noscript', 'object', 'option', 'script', 'select', 'style', 'svg',
        'template', 'textarea',
    ], true);
    $tagAttributes = [
        'a' => ['href', 'rel'],
        'audio' => ['controls', 'loop', 'muted', 'preload', 'src'],
        'blockquote' => ['cite'],
        'img' => ['alt', 'height', 'loading', 'src', 'title', 'width'],
        'li' => ['value'],
        'ol' => ['reversed', 'start', 'type'],
        'source' => ['src', 'type'],
        'td' => ['colspan', 'rowspan'],
        'th' => ['colspan', 'rowspan', 'scope'],
        'time' => ['datetime'],
        'video' => ['controls', 'height', 'loop', 'muted', 'playsinline', 'poster', 'preload', 'src', 'width'],
    ];
    $globalAttributes = ['class', 'dir', 'lang', 'title'];
    $booleanAttributes = ['controls', 'loop', 'muted', 'playsinline', 'reversed'];

    $document = new DOMDocument('1.0', 'UTF-8');
    $previousErrors = libxml_use_internal_errors(true);
    try {
        $loaded = $document->loadHTML(
            '<?xml encoding="utf-8" ?><div data-micropub-sanitizer-root="1">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
    }
    if (!$loaded) {
        return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
    $xpath = new DOMXPath($document);
    $root = $xpath->query('//*[@data-micropub-sanitizer-root="1"]')->item(0);
    if (!$root instanceof DOMElement) {
        return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    $sanitizeNode = function (DOMNode $node) use (&$sanitizeNode, $allowedTags, $discardTags, $tagAttributes, $globalAttributes, $booleanAttributes): void {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                $node->removeChild($child);
                continue;
            }
            if ($child instanceof DOMElement) {
                $sanitizeNode($child);
            }
        }
        if (!$node instanceof DOMElement || $node->hasAttribute('data-micropub-sanitizer-root')) {
            return;
        }

        $tag = strtolower($node->tagName);
        if (isset($discardTags[$tag])) {
            $node->parentNode?->removeChild($node);
            return;
        }
        if (!isset($allowedTags[$tag])) {
            $parent = $node->parentNode;
            if ($parent !== null) {
                while ($node->firstChild !== null) {
                    $parent->insertBefore($node->firstChild, $node);
                }
                $parent->removeChild($node);
            }
            return;
        }

        $allowedAttributes = array_fill_keys(array_merge($globalAttributes, $tagAttributes[$tag] ?? []), true);
        foreach (iterator_to_array($node->attributes) as $attribute) {
            $name = strtolower($attribute->name);
            $value = $attribute->value;
            if (!isset($allowedAttributes[$name])) {
                $node->removeAttributeNode($attribute);
                continue;
            }
            if (in_array($name, ['href', 'cite'], true)) {
                $safe = micropub_sanitize_url_attribute($value, $name === 'href', $name === 'href');
                if ($safe === null) {
                    $node->removeAttribute($name);
                } else {
                    $node->setAttribute($name, $safe);
                }
                continue;
            }
            if (in_array($name, ['src', 'poster'], true)) {
                $safe = micropub_sanitize_url_attribute($value);
                if ($safe === null) {
                    $node->removeAttribute($name);
                } else {
                    $node->setAttribute($name, $safe);
                }
                continue;
            }
            if ($name === 'class') {
                $classes = array_values(array_filter(
                    preg_split('/\s+/u', trim($value)) ?: [],
                    static fn(string $class): bool => preg_match('/^[A-Za-z0-9_-]{1,64}$/', $class) === 1
                ));
                $classes = array_slice(array_unique($classes), 0, 12);
                $classes === [] ? $node->removeAttribute($name) : $node->setAttribute($name, implode(' ', $classes));
                continue;
            }
            if (in_array($name, ['width', 'height', 'colspan', 'rowspan'], true)) {
                $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 8192]]);
                $number === false ? $node->removeAttribute($name) : $node->setAttribute($name, (string) $number);
                continue;
            }
            if (in_array($name, ['start', 'value'], true)) {
                filter_var($value, FILTER_VALIDATE_INT) === false ? $node->removeAttribute($name) : $node->setAttribute($name, (string) ((int) $value));
                continue;
            }
            if ($name === 'loading' && !in_array(strtolower($value), ['eager', 'lazy'], true)) {
                $node->removeAttribute($name);
                continue;
            }
            if ($name === 'preload' && !in_array(strtolower($value), ['auto', 'metadata', 'none'], true)) {
                $node->removeAttribute($name);
                continue;
            }
            if ($name === 'dir' && !in_array(strtolower($value), ['auto', 'ltr', 'rtl'], true)) {
                $node->removeAttribute($name);
                continue;
            }
            if ($name === 'lang' && !preg_match('/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/', $value)) {
                $node->removeAttribute($name);
                continue;
            }
            if ($name === 'scope' && !in_array(strtolower($value), ['col', 'colgroup', 'row', 'rowgroup'], true)) {
                $node->removeAttribute($name);
                continue;
            }
            if ($name === 'type') {
                $valid = $tag === 'ol'
                    ? in_array($value, ['1', 'a', 'A', 'i', 'I'], true)
                    : preg_match('#^(?:audio|image|video)/[A-Za-z0-9.+-]{1,80}$#', $value) === 1;
                if (!$valid) {
                    $node->removeAttribute($name);
                }
                continue;
            }
            if ($name === 'rel') {
                $tokens = array_values(array_intersect(
                    preg_split('/\s+/u', strtolower(trim($value))) ?: [],
                    ['alternate', 'author', 'bookmark', 'external', 'help', 'license', 'me', 'nofollow', 'noopener', 'noreferrer', 'tag']
                ));
                $tokens = array_values(array_unique(array_merge($tokens, ['noopener', 'noreferrer'])));
                $node->setAttribute($name, implode(' ', $tokens));
                continue;
            }
            if (in_array($name, $booleanAttributes, true)) {
                $node->setAttribute($name, $name);
                continue;
            }
            if (mb_strlen($value) > 2000) {
                $node->setAttribute($name, mb_substr($value, 0, 2000));
            }
        }
    };
    $sanitizeNode($root);

    $sanitized = '';
    foreach ($root->childNodes as $child) {
        $sanitized .= $document->saveHTML($child);
    }
    return $sanitized;
}

function micropub_content_value(array $properties): array
{
    $value = $properties['content'][0] ?? '';
    if (is_string($value)) {
        return [$value, 'markdown'];
    }
    if (is_array($value) && isset($value['html']) && is_string($value['html'])) {
        return [micropub_sanitize_html($value['html']), 'html'];
    }
    return ['', 'markdown'];
}

function micropub_note_title(string $content, string $published): string
{
    $visibleContent = preg_replace(
        [
            '/!\[[^\]\r\n]*\]\((?:[^()\r\n]|\([^()\r\n]*\))*\)/u',
            '/!\[[^\]\r\n]*\]\[[^\]\r\n]*\]/u',
            '/^\s*\[[^\]\r\n]+\]:\s+\S+.*$/mu',
        ],
        ' ',
        $content
    );
    $plain = trim(preg_replace('/\s+/u', ' ', strip_tags($visibleContent ?? $content)) ?? '');
    if ($plain !== '') {
        return mb_substr($plain, 0, 80);
    }
    return 'Note ' . format_datetime_for_display($published, load_config(), 'Y-m-d H:i');
}

function micropub_supported_property_names(): array
{
    return [
        'name', 'summary', 'content', 'published', 'category', 'photo', 'video', 'audio',
        'in-reply-to', 'like-of', 'repost-of', 'bookmark-of', 'rsvp', 'syndication', 'post-status',
    ];
}

function micropub_supported_post_types(): array
{
    return [
        ['type' => 'article', 'name' => 'Article'],
        ['type' => 'note', 'name' => 'Note'],
        ['type' => 'photo', 'name' => 'Photo'],
        ['type' => 'video', 'name' => 'Video'],
        ['type' => 'reply', 'name' => 'Reply'],
        ['type' => 'like', 'name' => 'Like'],
        ['type' => 'repost', 'name' => 'Repost'],
        ['type' => 'bookmark', 'name' => 'Bookmark'],
        ['type' => 'rsvp', 'name' => 'RSVP'],
    ];
}

function micropub_config(): array
{
    return [
        'media-endpoint' => micropub_media_endpoint_url(),
        'syndicate-to' => social_syndication_targets(),
        'post-types' => micropub_supported_post_types(),
    ];
}

function micropub_query_window(mixed $limit, mixed $offset, int $defaultLimit = 30, int $maximumLimit = 100): array
{
    $parse = static function (mixed $value, string $name, int $default): int {
        if ($value === null || $value === '') return $default;
        if (is_array($value) || filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0) {
            throw new MicropubProtocolException('invalid_request', 'The ' . $name . ' value must be a non-negative integer.');
        }
        return (int) $value;
    };
    return [min($parse($limit, 'limit', $defaultLimit), $maximumLimit), $parse($offset, 'offset', 0)];
}

function micropub_categories(string $filter = '', int $limit = 100, int $offset = 0, ?array $posts = null): array
{
    $categories = [];
    $posts ??= get_all_posts_meta(true);
    foreach ($posts as $post) {
        foreach ((array) ($post['tags'] ?? []) as $tag) {
            $tag = trim((string) $tag);
            if ($tag === '' || ($filter !== '' && mb_stripos($tag, $filter) === false)) continue;
            $categories[mb_strtolower($tag)] ??= $tag;
        }
    }
    $categories = array_values($categories);
    natcasesort($categories);
    return array_values(array_slice($categories, $offset, $limit));
}

function micropub_properties_to_post(array $properties, array $commands = [], ?array $existing = null): array
{
    [$content, $contentFormat] = micropub_content_value($properties);
    $altContext = trim(micropub_first_string($properties, 'name') . "\n" . strip_tags($content));
    if ($contentFormat === 'html') {
        $content = plus_apply_media_alts_to_html($content, $altContext);
    } elseif ($contentFormat === 'markdown') {
        $content = plus_apply_media_alts_to_markdown($content, $altContext);
    }
    if (isset($properties['photo']) && is_array($properties['photo'])) {
        $properties['photo'] = plus_apply_media_alts_to_photos($properties['photo'], $altContext);
    }
    if (isset($properties['video']) && is_array($properties['video'])) {
        $properties['video'] = plus_apply_media_descriptions_to_videos($properties['video']);
    }
    $published = micropub_first_string($properties, 'published');
    $config = load_config();
    if ($published === '') {
        $published = current_site_datetime_for_storage($config);
    }
    $publishedDate = parse_post_datetime_with_timezone($published, $config);
    if ($publishedDate === null) {
        throw new MicropubProtocolException('invalid_request', 'The published value is not a valid date.');
    }
    $name = micropub_first_string($properties, 'name');
    $kind = $name === '' ? 'note' : 'article';
    $rsvpValues = micropub_string_values($properties, 'rsvp');
    if (count($rsvpValues) > 1 || ($rsvpValues !== [] && !in_array($rsvpValues[0], ['yes', 'no', 'maybe', 'interested'], true))) {
        throw new MicropubProtocolException('invalid_request', 'The rsvp value is not supported.');
    }
    $statusValue = micropub_first_string($properties, 'post-status');
    $statusValue = $statusValue !== '' ? $statusValue : trim((string) ($commands['mp-post-status'] ?? ''));
    if ($statusValue === '' && $existing !== null) {
        $status = (string) ($existing['status'] ?? 'draft');
    } elseif ($statusValue === '') {
        $status = 'published';
    } elseif (in_array($statusValue, ['draft', 'published'], true)) {
        $status = $statusValue;
    } else {
        throw new MicropubProtocolException('invalid_request', 'The post-status value is not supported.');
    }
    if ($status === 'published' && $publishedDate > new DateTimeImmutable('now', site_timezone_object($config))) {
        $status = 'scheduled';
    }
    $post = [
        'title' => $name !== '' ? $name : micropub_note_title($content, $published),
        'slug' => trim((string) ($commands['mp-slug'] ?? ($existing['slug'] ?? ''))),
        'date' => $published,
        'status' => $status,
        'tags' => array_values(array_unique(micropub_string_values($properties, 'category'))),
        'description' => micropub_first_string($properties, 'summary'),
        'content' => $content,
        'micropub_kind' => $kind,
        'micropub_content_format' => $contentFormat,
    ];
    if ($existing !== null) {
        $post['layout'] = (string) ($existing['layout'] ?? '');
        $post['feature_image'] = (string) ($existing['feature_image'] ?? '');
        $post['layout_fields'] = post_custom_front_matter_fields($existing);
        $post['social_announce'] = !empty($existing['social_announce']);
    }
    $requestedSyndication = $commands['mp-syndicate-to'] ?? [];
    $requestedSyndication = is_array($requestedSyndication) ? $requestedSyndication : [$requestedSyndication];
    foreach (social_syndication_targets() as $target) {
        if (in_array((string) $target['uid'], $requestedSyndication, true)) {
            $post['social_announce'] = true;
        }
    }
    if ($post['slug'] === '') {
        $post['slug'] = $kind === 'note'
            ? 'note-' . format_datetime_for_display($published, load_config(), 'Ymd-His')
            : $post['title'];
    }
    foreach (['photo', 'video', 'audio', 'in-reply-to', 'like-of', 'repost-of', 'bookmark-of', 'rsvp', 'syndication'] as $name) {
        $values = (array) ($properties[$name] ?? []);
        if ($values !== []) {
            $post['micropub_' . str_replace('-', '_', $name)] = json_encode($values, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
    }
    return $post;
}

function micropub_post_url(array $post): string
{
    return indieauth_base_url() . '/' . rawurlencode((string) $post['slug']);
}

function micropub_create(array $properties, array $commands = []): array
{
    $post = micropub_properties_to_post($properties, $commands);
    $error = null;
    if (!save_post($post, null, null, null, $error)) {
        throw new MicropubProtocolException('invalid_request', $error ?: 'The post could not be saved.');
    }
    return $post;
}

/** @return array{string,array} Keep document kind outside user-controlled front matter. */
function micropub_target(string $url): array
{
    $parts = parse_url($url);
    $base = indieauth_base_url();
    $prefix = (string) parse_url($base, PHP_URL_PATH) . '/';
    $path = (string) ($parts['path'] ?? '');
    if (!is_array($parts) || indieauth_url_origin($url) !== indieauth_url_origin($base)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || !str_starts_with($path, $prefix)) {
        throw new MicropubProtocolException('invalid_request', 'The URL does not belong to this site.');
    }
    $segment = substr($path, strlen($prefix));
    if (str_ends_with($segment, '/')) $segment = substr($segment, 0, -1);
    $slug = rawurldecode($segment);
    if ($slug === '' || rawurlencode($slug) !== $segment || strpbrk($slug, "/\\") !== false
        || preg_match('/[\x00-\x1f\x7f]/', $slug)) {
        throw new MicropubProtocolException('invalid_request', 'Invalid content URL.');
    }

    if (!pureblog_content_index_unique_slug($slug)) {
        throw new MicropubProtocolException('invalid_request', 'Expected a unique content URL.');
    }
    $post = get_post_by_slug($slug, true);
    $page = get_page_by_slug($slug, true);
    if ($post !== null && $page === null) return ['post', $post];
    // Page routes, private documents and generated templates belong to the site.
    if ($post === null && $page !== null && $page['status'] === 'published'
        && $slug === slugify($slug) && $page['path'] === PUREBLOG_PAGES_PATH . '/' . $slug . '.md'
        && apply_filter('on_micropub_page_allowed', false, $page) === true) {
        // The normal parser trims leading whitespace. Never offer an edit that
        // would silently drop a first-line Markdown indent or stale file data.
        $raw = file_get_contents($page['path']);
        $parts = explode("\n---\n", str_replace("\r\n", "\n", (string) $raw), 2);
        if (isset($parts[1]) && in_array($parts[1], [$page['content'], "\n" . $page['content']], true)
            && pureblog_content_index_record('page', $page['path'])['content_signature'] === $page['content_signature']) {
            return ['page', $page];
        }
    }
    throw new MicropubProtocolException('invalid_request', 'No unique editable document at this URL.');
}

function micropub_post_from_url(string $url): array
{
    [$kind, $post] = micropub_target($url);
    if ($kind !== 'post') throw new MicropubProtocolException('invalid_request', 'Expected a post URL.');
    return $post;
}

function micropub_markdown_source(string $content): string
{
    return str_ends_with($content, "\n") ? substr($content, 0, -1) : $content;
}

function micropub_target_source(string $url, array $requested): array
{
    [$kind, $item] = micropub_target($url);
    if ($kind === 'post') return micropub_source($item, $requested);
    $properties = [
        'url' => [indieauth_base_url() . '/' . rawurlencode($item['slug']) . '/'],
        'name' => [$item['title']],
        'content' => [micropub_markdown_source($item['content'])],
        'post-status' => ['published'],
    ];
    return micropub_source_response($properties, $requested);
}

function micropub_update_target(array $input): void
{
    $url = $input['url'] ?? null;
    if (!is_string($url)) throw new MicropubProtocolException('invalid_request', 'Expected a URL.');
    pureblog_with_content_mutation_lock(static function () use ($url, $input): void {
        [$kind, $item] = micropub_target($url);
        if ($kind === 'post') {
            micropub_apply_update($item, $input);
            return;
        }
        micropub_update_page($item, $input);
    });
}

function micropub_update_page(array $page, array $input): void
{
    $replace = $input['replace'] ?? null;
    if (array_diff(array_keys($input), ['action', 'url', 'replace', 'add', 'delete', 'access_token'])
        || !is_array($replace) || array_diff(array_keys($replace), ['name', 'content', 'post-status'])
        || (!array_key_exists('name', $replace) && !array_key_exists('content', $replace))
        || (array_key_exists('post-status', $replace) && $replace['post-status'] !== ['published'])
        || (array_key_exists('add', $input) && $input['add'] !== [])
        || (array_key_exists('delete', $input) && $input['delete'] !== [])) {
        throw new MicropubProtocolException('invalid_request', 'Pages support replacing name and Markdown content only.');
    }
    // Drop exactly the writer-owned line ending, including for title-only edits.
    $page['content'] = micropub_markdown_source($page['content']);
    foreach (['name' => 'title', 'content' => 'content'] as $name => $field) {
        if (!array_key_exists($name, $replace)) continue;
        $values = $replace[$name];
        if (!is_array($values) || count($values) !== 1 || !is_string($values[0] ?? null)
            || trim($values[0]) === '' || str_contains($values[0], "\0")
            || ($name === 'content' && ltrim($values[0]) !== $values[0])
            || ($name === 'name' && (strpbrk($values[0], "\r\n") !== false || trim($values[0]) === '|'))) {
            throw new MicropubProtocolException('invalid_request', 'Expected a single non-empty text value.');
        }
        $page[$field] = $values[0];
    }
    $slug = $page['slug'];
    if (slug_in_use($slug, 'page', $slug) || apply_filter('on_micropub_page_allowed', false, $page) !== true) {
        throw new MicropubProtocolException('invalid_request', 'The page cannot retain its route.');
    }
    if (!save_page($page, $slug, 'published', $error, preserveMetadata: true)) {
        throw new MicropubProtocolException('invalid_request', 'The page could not be updated.');
    }
}

function micropub_post_to_properties(array $post): array
{
    $content = micropub_markdown_source((string) ($post['content'] ?? ''));
    $properties = [
        'url' => [micropub_post_url($post)],
        'content' => ($post['micropub_content_format'] ?? '') === 'html'
            ? [['html' => $content]]
            : [$content],
        'published' => [(string) ($post['date'] ?? '')],
        'category' => array_values((array) ($post['tags'] ?? [])),
    ];
    $status = (string) ($post['status'] ?? 'draft');
    if (in_array($status, ['draft', 'published'], true)) {
        $properties['post-status'] = [$status];
    }
    if (($post['micropub_kind'] ?? 'article') !== 'note') {
        $properties['name'] = [(string) ($post['title'] ?? '')];
    }
    if (trim((string) ($post['description'] ?? '')) !== '') {
        $properties['summary'] = [(string) $post['description']];
    }
    foreach (['photo', 'video', 'audio', 'in-reply-to', 'like-of', 'repost-of', 'bookmark-of', 'rsvp', 'syndication'] as $name) {
        $key = 'micropub_' . str_replace('-', '_', $name);
        if (!empty($post[$key])) {
            $decoded = json_decode((string) $post[$key], true);
            if (is_array($decoded)) {
                $properties[$name] = array_values($decoded);
            }
        }
    }
    return $properties;
}

function micropub_source_list(int $limit = 30, int $offset = 0, ?array $posts = null): array
{
    $items = [];
    $posts ??= get_all_posts(true);
    foreach (array_slice($posts, $offset, $limit) as $post) {
        $items[] = ['type' => ['h-entry'], 'properties' => micropub_post_to_properties($post)];
    }
    return ['items' => $items];
}

function micropub_source(array $post, array $requested = []): array
{
    return micropub_source_response(micropub_post_to_properties($post), $requested);
}

function micropub_source_response(array $properties, array $requested): array
{
    if ($requested !== []) {
        $properties = array_intersect_key($properties, array_fill_keys($requested, true));
        return ['properties' => $properties];
    }
    return ['type' => ['h-entry'], 'properties' => $properties];
}

function micropub_apply_update(array $post, array $request): array
{
    if (!array_key_exists('replace', $request)
        && !array_key_exists('add', $request)
        && !array_key_exists('delete', $request)) {
        throw new MicropubProtocolException('invalid_request', 'An update operation is required.');
    }
    if (array_key_exists('delete', $request) && !is_array($request['delete'])) {
        throw new MicropubProtocolException('invalid_request', 'Delete values must be an array or object.');
    }
    $properties = micropub_post_to_properties($post);
    $statusTouched = array_key_exists('post-status', (array) ($request['replace'] ?? []))
        || array_key_exists('post-status', (array) ($request['add'] ?? []));
    foreach ((array) ($request['replace'] ?? []) as $name => $values) {
        if (!is_array($values)) {
            throw new MicropubProtocolException('invalid_request', 'Replace values must be arrays.');
        }
        if (in_array($name, micropub_supported_property_names(), true)) {
            $properties[$name] = array_values($values);
        }
    }
    foreach ((array) ($request['add'] ?? []) as $name => $values) {
        if (!is_array($values)) {
            throw new MicropubProtocolException('invalid_request', 'Add values must be arrays.');
        }
        if (in_array($name, micropub_supported_property_names(), true)) {
            $properties[$name] = array_values(array_merge((array) ($properties[$name] ?? []), $values));
        }
    }
    $delete = $request['delete'] ?? [];
    if (is_array($delete)) {
        foreach ($delete as $name => $values) {
            if (is_int($name) && is_string($values)) {
                $statusTouched = $statusTouched || $values === 'post-status';
                unset($properties[$values]);
            } elseif (is_string($name) && is_array($values) && isset($properties[$name])) {
                $statusTouched = $statusTouched || $name === 'post-status';
                $properties[$name] = array_values(array_filter(
                    (array) $properties[$name],
                    static fn(mixed $value): bool => !in_array($value, $values, true)
                ));
                if ($properties[$name] === []) {
                    unset($properties[$name]);
                }
            }
        }
    }
    $updated = micropub_properties_to_post($properties, ['mp-slug' => (string) $post['slug']], $post);
    if (($post['status'] ?? '') === 'scheduled' && !$statusTouched) {
        $updated['status'] = 'scheduled';
    }
    foreach ($post as $key => $value) {
        if (str_starts_with((string) $key, 'micropub_') && !array_key_exists($key, $updated)) {
            $updated[$key] = '';
        }
    }
    $error = null;
    if (!save_post($updated, (string) $post['slug'], (string) $post['date'], (string) $post['status'], $error)) {
        throw new MicropubProtocolException('invalid_request', $error ?: 'The post could not be updated.');
    }
    return $updated;
}

plus_register_capability('micropub.server', 1, 0);
