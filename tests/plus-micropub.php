<?php

declare(strict_types=1);

function micropub_test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function micropub_test_throws(callable $operation, string $errorName): void
{
    try {
        $operation();
    } catch (MicropubProtocolException $error) {
        micropub_test_assert($error->micropubError === $errorName, 'Unexpected Micropub error.');
        return;
    }
    throw new RuntimeException('Expected Micropub error: ' . $errorName);
}

$root = sys_get_temp_dir() . '/pureblog-plus-micropub-' . bin2hex(random_bytes(8));
define('PUREBLOG_PLUS_DATA_PATH', $root . '/plus');

try {
    require dirname(__DIR__) . '/functions.php';

    micropub_test_assert(!is_dir(PUREBLOG_PLUS_DATA_PATH), 'Micropub initialized storage eagerly.');

    [$formProperties, $formCommands] = micropub_parse_create([
        'h' => 'entry',
        'content' => 'Hello world',
        'category' => ['one', 'two'],
        'mp-slug' => 'hello-world',
        'access_token' => 'secret',
    ], false);
    micropub_test_assert($formProperties['content'] === ['Hello world'], 'Form content was not normalized.');
    micropub_test_assert($formProperties['category'] === ['one', 'two'], 'Repeated form values were lost.');
    micropub_test_assert(!isset($formProperties['access_token'], $formProperties['mp-slug']), 'Reserved form values became post properties.');
    micropub_test_assert($formCommands['mp-slug'] === 'hello-world', 'Form command was lost.');

    [$jsonProperties, $jsonCommands] = micropub_parse_create([
        'type' => ['h-entry'],
        'properties' => [
            'name' => ['An article'],
            'content' => [['html' => '<p>Body</p>']],
            'category' => ['alpha'],
            'mp-slug' => ['custom-slug'],
        ],
    ], true);
    micropub_test_assert($jsonCommands['mp-slug'] === 'custom-slug', 'JSON command was lost.');
    $article = micropub_properties_to_post($jsonProperties, $jsonCommands);
    micropub_test_assert($article['title'] === 'An article' && $article['slug'] === 'custom-slug', 'Article mapping failed.');
    micropub_test_assert($article['micropub_content_format'] === 'html', 'HTML content format was lost.');
    micropub_test_assert(micropub_config()['post-types'] === micropub_supported_post_types(), 'Supported post types were not advertised.');
    micropub_test_assert(in_array(['type' => 'bookmark', 'name' => 'Bookmark'], micropub_supported_post_types(), true), 'Bookmark support was not advertised.');

    $hostileHtmlPost = micropub_properties_to_post([
        'name' => ['Untrusted HTML'],
        'content' => [[
            'html' => '<p class="lead">Allowed <a href="https://example.test/">link</a></p>'
                . '<script>window.pureblogOwned = true</script>'
                . '<img src="https://example.test/image.jpg" onerror="window.pureblogOwned = true">'
                . '<a href="java&#x09;script:window.pureblogOwned=true">unsafe link</a>'
                . '<svg><script>window.pureblogOwned = true</script></svg>'
                . '<form action="/admin/edit-post.php"><button>overwrite</button></form>',
        ]],
    ]);
    micropub_test_assert(!str_contains(strtolower($hostileHtmlPost['content']), '<script'), 'Micropub HTML retained a script element in storage.');
    micropub_test_assert(!str_contains(strtolower($hostileHtmlPost['content']), 'onerror'), 'Micropub HTML retained an event handler in storage.');
    micropub_test_assert(!str_contains(strtolower($hostileHtmlPost['content']), 'javascript:'), 'Micropub HTML retained an active URL in storage.');
    micropub_test_assert(str_contains($hostileHtmlPost['content'], '<p class="lead">'), 'Micropub HTML sanitization removed allowed formatting.');
    micropub_test_assert(str_contains($hostileHtmlPost['content'], 'href="https://example.test/"'), 'Micropub HTML sanitization removed an allowed HTTPS link.');
    $hostileHtmlRendered = render_post_content($hostileHtmlPost);
    micropub_test_assert(!str_contains(strtolower($hostileHtmlRendered), '<script'), 'Stored Micropub HTML rendered an active script element.');
    micropub_test_assert(!str_contains(strtolower($hostileHtmlRendered), 'onerror'), 'Stored Micropub HTML rendered an event handler.');
    micropub_test_assert(!str_contains(strtolower($hostileHtmlRendered), 'javascript:'), 'Stored Micropub HTML rendered an active URL.');
    $legacyHostileHtmlRendered = render_post_content(array_replace($hostileHtmlPost, [
        'content' => '<p>Legacy</p><script>window.pureblogOwned = true</script><img src="https://example.test/image.jpg" onerror="window.pureblogOwned = true">',
    ]));
    micropub_test_assert(!str_contains(strtolower($legacyHostileHtmlRendered), '<script'), 'Previously stored Micropub HTML rendered an active script element.');
    micropub_test_assert(!str_contains(strtolower($legacyHostileHtmlRendered), 'onerror'), 'Previously stored Micropub HTML rendered an event handler.');

    $hostileMarkdownPost = micropub_properties_to_post([
        'name' => ['Untrusted Markdown'],
        'content' => ['**Allowed** [unsafe](javascript:window.pureblogOwned=true)'
            . '<script>window.pureblogOwned = true</script>'
            . '<form action="/admin/edit-post.php"><button>overwrite</button></form>'],
    ]);
    $hostileMarkdownRendered = render_post_content($hostileMarkdownPost);
    micropub_test_assert(str_contains($hostileMarkdownRendered, '<strong>Allowed</strong>'), 'Safe Micropub Markdown formatting was lost.');
    micropub_test_assert(!str_contains(strtolower($hostileMarkdownRendered), '<script'), 'Micropub Markdown rendered an active raw HTML script.');
    micropub_test_assert(!str_contains(strtolower($hostileMarkdownRendered), '<form'), 'Micropub Markdown rendered an active raw HTML form.');
    micropub_test_assert(!str_contains(strtolower($hostileMarkdownRendered), 'javascript:'), 'Micropub Markdown rendered an active link URL.');

    $note = micropub_properties_to_post([
        'content' => ['A short untitled note'],
        'category' => ['notes'],
        'photo' => [['value' => 'https://example.test/photo.jpg', 'alt' => 'Example']],
    ]);
    micropub_test_assert($note['micropub_kind'] === 'note', 'Untitled entry was not mapped as a note.');
    micropub_test_assert($note['micropub_content_format'] === 'markdown', 'String content did not enter the Markdown pipeline.');
    micropub_test_assert(str_starts_with($note['slug'], 'note-'), 'Note did not receive a stable generated slug.');
    $source = micropub_source($note);
    micropub_test_assert(!isset($source['properties']['name']), 'Generated note title leaked into source properties.');
    micropub_test_assert($source['properties']['content'] === ['A short untitled note'], 'Note content changed in source query.');
    micropub_test_assert($source['properties']['url'] === [micropub_post_url($note)], 'Canonical post URL was missing from source.');
    micropub_test_assert($source['properties']['photo'][0]['alt'] === 'Example', 'Nested photo metadata was lost.');
    $mediaHtml = render_post_media($note);
    micropub_test_assert(str_contains($mediaHtml, 'alt="Example"'), 'Photo accessibility text was not rendered.');

    $noteWithMarkdownImages = micropub_properties_to_post([
        'content' => [
            "was für ein entwurf\n\n"
            . '![Wand mit gelbem Neon-Schriftzug](https://media.example.test/one.png)' . "\n\n"
            . '![Gegrillter Blumenkohl mit Brokkoli](https://media.example.test/two.png)',
        ],
        'published' => ['2026-11-22 23:50'],
    ]);
    micropub_test_assert(
        $noteWithMarkdownImages['title'] === 'was für ein entwurf',
        'Markdown image syntax or alt text leaked into the generated note title.'
    );
    $imageOnlyNote = micropub_properties_to_post([
        'content' => ['![A descriptive image alt](https://media.example.test/image.png)'],
        'published' => ['2026-11-22 23:50'],
    ]);
    micropub_test_assert(
        str_starts_with($imageOnlyNote['title'], 'Note 2026-11-22'),
        'An image-only note did not use the dated note-title fallback.'
    );

    $videoPost = micropub_properties_to_post([
        'content' => ['A short video'],
        'video' => [['value' => 'https://example.test/clip.mp4', 'alt' => 'Fish feeding in an aquarium']],
    ]);
    $videoHtml = render_post_media($videoPost);
    micropub_test_assert(str_contains($videoHtml, 'class="micropub-video"'), 'Micropub video marker was not rendered.');
    micropub_test_assert(str_contains($videoHtml, 'controls playsinline preload="metadata"'), 'Micropub video fallback controls changed.');
    micropub_test_assert(str_contains($videoHtml, 'aria-label="Fish feeding in an aquarium"'), 'Video accessibility text was not rendered.');
    micropub_test_assert(!str_contains($videoHtml, '<figcaption>'), 'Video accessibility text became a visible duplicate.');

    $nativePost = [
        'title' => 'Native Markdown', 'slug' => 'native-markdown', 'date' => '2026-11-15 10:00',
        'status' => 'published', 'tags' => [], 'description' => '', 'content' => '**Markdown**',
        'layout' => 'essay', 'feature_image' => '/content/images/native/cover.jpg', 'custom_byline' => 'Rene',
    ];
    $nativeMapped = micropub_properties_to_post(micropub_post_to_properties($nativePost), [], $nativePost);
    micropub_test_assert($nativeMapped['micropub_content_format'] === 'markdown', 'Native Markdown format was not preserved.');
    micropub_test_assert($nativeMapped['layout'] === 'essay' && $nativeMapped['feature_image'] !== '', 'Native presentation fields were not preserved.');
    micropub_test_assert($nativeMapped['layout_fields']['custom_byline'] === 'Rene', 'Custom front matter was not preserved.');

    plus_database()->prepare(
        'INSERT INTO plus_social_connection (id,instance_url,access_token,account_id,account_name,updated_at) VALUES (1,?,?,?,?,?)'
    )->execute(['https://social.example', 'access-token', 'account-1', 'rene@social.example', 1000]);
    [$syndicatedProperties, $syndicatedCommands] = micropub_parse_create([
        'type' => ['h-entry'],
        'properties' => [
            'name' => ['Syndicated article'],
            'content' => ['Published from OutPost'],
            'mp-syndicate-to' => ['https://social.example'],
        ],
    ], true);
    $syndicatedPost = micropub_properties_to_post($syndicatedProperties, $syndicatedCommands);
    micropub_test_assert(!empty($syndicatedPost['social_announce']), 'JSON mp-syndicate-to did not select the connected social announcement path.');

    $outpostPost = micropub_properties_to_post([
        'name' => ['Autumn walk'],
        'content' => ['Written from OutPost'],
        'category' => ['Photos', 'Personal'],
        'bookmark-of' => ['https://example.test/article'],
        'rsvp' => ['maybe'],
        'post-status' => ['draft'],
    ]);
    $outpostSource = micropub_source($outpostPost);
    micropub_test_assert($outpostPost['status'] === 'draft', 'OutPost draft status was not preserved.');
    micropub_test_assert($outpostSource['properties']['bookmark-of'] === ['https://example.test/article'], 'Bookmark target was not preserved.');
    micropub_test_assert($outpostSource['properties']['rsvp'] === ['maybe'], 'RSVP value was not preserved.');
    $outpostRelationships = render_post_relationships($outpostPost);
    micropub_test_assert(str_contains($outpostRelationships, 'class="u-bookmark-of"'), 'Bookmark relationship was not rendered as Microformats2.');
    micropub_test_assert(str_contains($outpostRelationships, 'class="p-rsvp" value="maybe"'), 'RSVP was not rendered as Microformats2.');
    micropub_test_throws(static function (): void {
        micropub_properties_to_post(['content' => ['Invalid RSVP'], 'rsvp' => ['later']]);
    }, 'invalid_request');
    $listed = micropub_source_list(1, 0, [$outpostPost, $note]);
    micropub_test_assert(count($listed['items']) === 1, 'Post-list limit was not applied.');
    micropub_test_assert($listed['items'][0]['properties']['post-status'] === ['draft'], 'Post list omitted draft status.');
    $scheduledSource = micropub_source(array_replace($outpostPost, ['status' => 'scheduled']));
    micropub_test_assert(!isset($scheduledSource['properties']['post-status']), 'Scheduled post was misrepresented as a Micropub draft.');
    micropub_test_assert(
        micropub_properties_to_post($scheduledSource['properties'], [], array_replace($outpostPost, ['status' => 'scheduled']))['status'] === 'scheduled',
        'Editing a scheduled post without a status change removed its schedule.'
    );
    micropub_test_assert(in_array('micropub_bookmark_of', post_protocol_metadata_fields(), true), 'Bookmark metadata was absent from the canonical persistence contract.');
    micropub_test_assert(
        micropub_categories('per', 10, 0, [
            ['tags' => ['Photos', 'Personal']],
            ['tags' => ['personal', 'Film']],
        ]) === ['Personal'],
        'Category query did not filter and deduplicate tags.'
    );
    micropub_test_assert(micropub_query_window('500', '2') === [100, 2], 'Query limits were not bounded.');
    micropub_test_throws(static fn(): array => micropub_query_window('-1', null), 'invalid_request');
    $futurePost = micropub_properties_to_post([
        'name' => ['Scheduled from OutPost'],
        'content' => ['Not public yet'],
        'published' => ['2099-01-02T10:00:00+01:00'],
        'post-status' => ['published'],
    ]);
    micropub_test_assert($futurePost['status'] === 'scheduled', 'A future published date bypassed the canonical scheduler.');

    $draftPost = array_replace($nativePost, ['status' => 'draft']);
    $draftProperties = micropub_post_to_properties($draftPost);
    unset($draftProperties['post-status']);
    $draftMapped = micropub_properties_to_post($draftProperties, [], $draftPost);
    micropub_test_assert($draftMapped['status'] === 'draft', 'Removing post-status unexpectedly published a draft.');
    micropub_test_throws(static function (): void {
        micropub_properties_to_post(['content' => ['Do not publish'], 'post-status' => ['unexpected']]);
    }, 'invalid_request');

    micropub_test_throws(static function (): void {
        micropub_parse_create(['type' => ['h-entry'], 'properties' => ['content' => 'not-an-array']], true);
    }, 'invalid_request');
    micropub_test_throws(static function (): void {
        micropub_parse_create(['h' => 'event', 'content' => 'No'], false);
    }, 'invalid_request');
    micropub_test_throws(static function () use ($nativePost): void {
        micropub_apply_update($nativePost, ['action' => 'update']);
    }, 'invalid_request');

    $verifier = str_repeat('A', 43);
    $challenge = indieauth_base64url(hash('sha256', $verifier, true));
    $code = indieauth_issue_authorization_code(
        'https://client.example/app',
        'https://client.example/callback',
        indieauth_canonical_me(),
        ['create'],
        $challenge
    );
    $tokenResponse = indieauth_exchange_authorization_code(
        $code,
        'https://client.example/app',
        'https://client.example/callback',
        $verifier,
        true
    );
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokenResponse['access_token'];
    micropub_test_assert(micropub_require_token('create')['client_id'] === 'https://client.example/app', 'Create scope was rejected.');
    micropub_test_assert(micropub_require_any_scope(['create', 'media'])['client_id'] === 'https://client.example/app', 'Create token was rejected by the Media Endpoint contract.');
    micropub_test_throws(static fn(): array => micropub_require_token('update'), 'insufficient_scope');
    unset($_SERVER['HTTP_AUTHORIZATION']);

    echo "PASS: Micropub parsing, content mapping, source properties, commands, tokens, and scope boundaries\n";
} finally {
    if (is_dir($root)) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($root);
    }
}
