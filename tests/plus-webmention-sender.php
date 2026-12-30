<?php

declare(strict_types=1);

function sender_test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function sender_test_remove_tree(string $path): void
{
    if (!is_dir($path)) return;
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($path);
}

$root = sys_get_temp_dir() . '/pureblog-plus-webmention-sender-' . bin2hex(random_bytes(8));
define('PUREBLOG_PLUS_DATA_PATH', $root . '/plus');

try {
    require dirname(__DIR__) . '/functions.php';

    $legacy = new PDO('sqlite::memory:');
    $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $legacy->exec("CREATE TABLE plus_webmention_deliveries (id INTEGER PRIMARY KEY,source_url TEXT,target_url TEXT,status TEXT,delivered_at INTEGER);CREATE TABLE plus_jobs (type TEXT,payload TEXT,state TEXT,available_at INTEGER,attempts INTEGER,max_attempts INTEGER,unique_key TEXT UNIQUE,created_at INTEGER,updated_at INTEGER);INSERT INTO plus_webmention_deliveries VALUES (1,'https://source.example/post','https://target.example/post','failed',NULL)");
    $GLOBALS['_pureblog_plus_migrations']['0012_webmention_delivery_lifecycle']($legacy);
    sender_test_assert((int) $legacy->query('SELECT referenced FROM plus_webmention_deliveries WHERE id=1')->fetchColumn() === 1, 'Upgrade migration did not preserve an existing delivery conservatively.');
    sender_test_assert((int) $legacy->query("SELECT COUNT(*) FROM plus_jobs WHERE type='webmention.reconcile' AND state='queued'")->fetchColumn() === 1, 'Upgrade migration did not queue bounded reference reconciliation.');
    sender_test_assert((int) $legacy->query('SELECT COUNT(*) FROM plus_webmention_actionable_failures')->fetchColumn() === 1, 'Upgrade migration did not create the actionable-failure owner view.');

    $terminalLegacy = new PDO('sqlite::memory:');
    $terminalLegacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $terminalLegacy->exec(
        "CREATE TABLE plus_webmention_deliveries ("
        . "id INTEGER PRIMARY KEY,endpoint_url TEXT NOT NULL DEFAULT '',status TEXT NOT NULL,"
        . "last_http_status INTEGER,last_error TEXT NOT NULL DEFAULT '',updated_at INTEGER NOT NULL);"
        . "INSERT INTO plus_webmention_deliveries VALUES "
        . "(1,'','failed',NULL,'Destination returned HTTP 404.',1),"
        . "(2,'https://target.example/webmention','failed',410,'Destination returned HTTP 410.',1),"
        . "(3,'https://target.example/webmention','failed',503,'Destination returned HTTP 503.',1)"
    );
    $GLOBALS['_pureblog_plus_migrations']['0016_webmention_terminal_status']($terminalLegacy);
    $terminalStatuses = $terminalLegacy->query('SELECT id,status,last_http_status FROM plus_webmention_deliveries ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    sender_test_assert(
        $terminalStatuses === [
            ['id' => 1, 'status' => 'unsupported', 'last_http_status' => 404],
            ['id' => 2, 'status' => 'unsupported', 'last_http_status' => 410],
            ['id' => 3, 'status' => 'failed', 'last_http_status' => 503],
        ],
        'Terminal-target migration changed the wrong delivery states.'
    );

    $discoveryLegacy = new PDO('sqlite::memory:');
    $discoveryLegacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $discoveryLegacy->exec(
        "CREATE TABLE plus_webmention_deliveries ("
        . "id INTEGER PRIMARY KEY,endpoint_url TEXT NOT NULL DEFAULT '',status TEXT NOT NULL,"
        . "last_http_status INTEGER,last_error TEXT NOT NULL DEFAULT '',updated_at INTEGER NOT NULL);"
        . "INSERT INTO plus_webmention_deliveries VALUES "
        . "(1,'','failed',NULL,'Webmention response is too large.',1),"
        . "(2,'','failed',NULL,'Destination returned HTTP 999.',1),"
        . "(3,'','failed',NULL,'SSL: certificate subject name does not match target hostname',1),"
        . "(4,'https://target.example/webmention','failed',NULL,'Webmention response is too large.',1)"
    );
    $GLOBALS['_pureblog_plus_migrations']['0017_webmention_discovery_terminal_status']($discoveryLegacy);
    $discoveryStatuses = $discoveryLegacy->query('SELECT id,status,last_http_status FROM plus_webmention_deliveries ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    sender_test_assert(
        $discoveryStatuses === [
            ['id' => 1, 'status' => 'unsupported', 'last_http_status' => null],
            ['id' => 2, 'status' => 'unsupported', 'last_http_status' => 999],
            ['id' => 3, 'status' => 'failed', 'last_http_status' => null],
            ['id' => 4, 'status' => 'failed', 'last_http_status' => null],
        ],
        'Discovery migration changed retryable or endpoint response failures.'
    );

    sender_test_assert(!is_dir(PUREBLOG_PLUS_DATA_PATH), 'Webmention sender initialized storage eagerly.');
    sender_test_assert(
        webmention_sender_request_headers('GET')[0] === 'Accept: text/html, application/xhtml+xml;q=0.9, */*;q=0.1',
        'Webmention discovery no longer asks for HTML.'
    );
    sender_test_assert(
        webmention_sender_request_headers('POST')[0] === 'Accept: application/json, text/plain;q=0.9, */*;q=0.1',
        'Webmention delivery still asks for a browser HTML response.'
    );
    $boundedResult = webmention_sender_request_result(
        200,
        ['content-type' => 'text/html', 'link' => '</webmention>; rel=webmention'],
        '<link rel="webmention" href="/html-webmention">',
        'https://large.example/post',
        false,
        true,
        'Failed writing body'
    );
    sender_test_assert(
        ($boundedResult['ok'] ?? false)
            && ($boundedResult['truncated'] ?? false)
            && $boundedResult['body'] === '<link rel="webmention" href="/html-webmention">'
            && $boundedResult['headers']['link'] === '</webmention>; rel=webmention',
        'Bounded target response discarded its safe prefix or headers.'
    );
    $boundedBody = 'first';
    sender_test_assert(
        webmention_sender_append_bounded_body($boundedBody, '-second', 8) === 0
            && $boundedBody === 'first-se',
        'Bounded target reader did not retain exactly the permitted response prefix.'
    );
    sender_test_assert(webmention_sender_schedule_content('post', [
        'title' => 'Empty', 'slug' => 'empty', 'status' => 'published', 'content' => 'No external link.',
    ], 900) === [], 'Link-free content created a delivery job.');
    sender_test_assert(!is_dir(PUREBLOG_PLUS_DATA_PATH), 'Link-free content initialized Webmention storage.');

    $post = [
        'title' => 'Source',
        'slug' => 'source',
        'status' => 'published',
        'content' => '[External](https://target.example/article#part) [Local](/demo)',
        'micropub_in_reply_to' => json_encode(['https://reply.example/original'], JSON_THROW_ON_ERROR),
        'micropub_bookmark_of' => json_encode(['https://bookmark.example/article'], JSON_THROW_ON_ERROR),
    ];
    $relationships = render_post_relationships($post);
    sender_test_assert(str_contains($relationships, 'class="u-in-reply-to"'), 'Micropub reply relationship was not rendered.');
    sender_test_assert(str_contains($relationships, 'class="u-bookmark-of"'), 'Micropub bookmark relationship was not rendered.');
    sender_test_assert(str_contains($relationships, 'https://reply.example/original'), 'Micropub reply target was not rendered.');
    $targets = webmention_sender_extract_targets('post', $post, 'http://localhost/source');
    sort($targets);
    sender_test_assert($targets === ['https://bookmark.example/article', 'https://reply.example/original', 'https://target.example/article#part'], 'Published external targets were not extracted correctly.');

    $headerResponse = static fn(string $url, string $method, array $form, int $limit): array => [
        'ok' => true,
        'status' => 200,
        'headers' => ['link' => '</header-endpoint?token=1>; rel="alternate webmention"'],
        'content_type' => 'text/html',
        'body' => '<link rel="webmention" href="/html-endpoint">',
        'url' => $url,
    ];
    sender_test_assert(
        webmention_sender_discover_endpoint('https://target.example/article', $headerResponse) === 'https://target.example/header-endpoint?token=1',
        'HTTP Link header did not take precedence during discovery.'
    );
    $largeHeaderResponse = static fn(string $url): array => [
        'ok' => true,
        'status' => 200,
        'headers' => ['link' => '</large-header-endpoint>; rel=webmention'],
        'content_type' => 'text/html',
        'body' => '<p>Bounded prefix</p>',
        'url' => $url,
        'truncated' => true,
        'error' => 'Webmention response is too large.',
    ];
    sender_test_assert(
        webmention_sender_discover_endpoint('https://large.example/article', $largeHeaderResponse) === 'https://large.example/large-header-endpoint',
        'A Link header was discarded when the target body reached its size boundary.'
    );
    $largeHtmlResponse = static fn(string $url): array => [
        'ok' => true,
        'status' => 200,
        'headers' => [],
        'content_type' => 'text/html',
        'body' => '<head><link rel="webmention" href="/large-html-endpoint"></head>',
        'url' => $url,
        'truncated' => true,
        'error' => 'Webmention response is too large.',
    ];
    sender_test_assert(
        webmention_sender_discover_endpoint('https://large.example/article', $largeHtmlResponse) === 'https://large.example/large-html-endpoint',
        'An endpoint in the bounded HTML prefix was discarded.'
    );
    sender_test_assert(
        webmention_sender_link_header_endpoint('</endpoint>; rel=webmention', 'https://target.example/article') === 'https://target.example/endpoint',
        'Unquoted Webmention relation was not discovered.'
    );
    sender_test_assert(
        webmention_sender_link_header_endpoint('</alternate>; rel=alternate; title="One, two", </wm>; rel=webmention', 'https://target.example/article') === 'https://target.example/wm',
        'Webmention relation after a quoted comma was not discovered.'
    );

    $requested = [];
    $redirectResponse = static function (string $url, string $method, array $form, int $limit) use (&$requested): array {
        $requested[] = $url;
        if (count($requested) === 1) {
            return ['ok' => false, 'status' => 302, 'headers' => ['location' => '/canonical'], 'body' => '', 'content_type' => 'text/html'];
        }
        return [
            'ok' => true,
            'status' => 200,
            'headers' => [],
            'content_type' => 'text/html',
            'body' => '<a rel="alternate webmention" href="wm">Endpoint</a>',
        ];
    };
    sender_test_assert(
        webmention_sender_discover_endpoint('https://target.example/original', $redirectResponse) === 'https://target.example/wm',
        'HTML endpoint was not resolved against the redirected target.'
    );
    sender_test_assert($requested === ['https://target.example/original', 'https://target.example/canonical'], 'Discovery redirect was not followed safely.');

    $jobs = webmention_sender_schedule_targets('http://localhost/source', ['https://target.example/article'], 1000);
    sender_test_assert(count($jobs) === 1, 'Webmention delivery job was not queued.');
    $staleGeneration = (int) $jobs[0]['payload']['generation'];
    webmention_sender_schedule_targets('http://localhost/source', ['https://target.example/article'], 1001);
    $delivery = webmention_sender_list()[0] ?? null;
    sender_test_assert(is_array($delivery) && $delivery['status'] === 'queued', 'Queued delivery was not stored.');
    sender_test_assert(count(webmention_sender_list(null, 1)) === 1, 'Delivery list limit was not applied.');

    $posted = [];
    $poster = static function (string $endpoint, array $form) use (&$posted): array {
        $posted = ['endpoint' => $endpoint, 'form' => $form];
        return ['ok' => true, 'status' => 202];
    };
    webmention_sender_deliver((int) $delivery['id'], $headerResponse, $poster, 1005, $staleGeneration);
    sender_test_assert($posted === [], 'Superseded delivery job was not ignored.');
    webmention_sender_deliver((int) $delivery['id'], $headerResponse, $poster, 1010);
    $sent = webmention_sender_get((int) $delivery['id']);
    sender_test_assert($sent !== null && $sent['status'] === 'sent' && (int) $sent['last_http_status'] === 202, 'Successful Webmention was not recorded.');
    sender_test_assert($posted['endpoint'] === 'https://target.example/header-endpoint?token=1', 'Discovered endpoint query was not preserved.');
    sender_test_assert($posted['form'] === ['source' => 'http://localhost/source', 'target' => 'https://target.example/article'], 'Webmention form fields were incorrect.');

    $inFlightGeneration = (int) $sent['generation'];
    $reschedulingPoster = static function () use ($delivery): array {
        webmention_sender_schedule_targets('http://localhost/source', ['https://target.example/article'], 1011);
        return ['ok' => true, 'status' => 202];
    };
    webmention_sender_deliver((int) $delivery['id'], $headerResponse, $reschedulingPoster, 1012, $inFlightGeneration);
    $rescheduledInFlight = webmention_sender_get((int) $delivery['id']);
    sender_test_assert(
        $rescheduledInFlight['status'] === 'queued' && (int) $rescheduledInFlight['generation'] === $inFlightGeneration + 1,
        'Stale in-flight delivery overwrote a newer queued generation.'
    );
    webmention_sender_deliver((int) $delivery['id'], $headerResponse, $poster, 1013, (int) $rescheduledInFlight['generation']);

    webmention_sender_schedule_targets('http://localhost/source', ['https://no-endpoint.example/post'], 1020);
    $unsupported = array_values(array_filter(webmention_sender_list(), static fn(array $item): bool => $item['target_url'] === 'https://no-endpoint.example/post'))[0];
    $noEndpointResponse = static fn(string $url, string $method, array $form, int $limit): array => [
        'ok' => true, 'status' => 200, 'headers' => [], 'content_type' => 'text/html', 'body' => '<p>No endpoint</p>',
    ];
    webmention_sender_deliver((int) $unsupported['id'], $noEndpointResponse, $poster, 1030);
    sender_test_assert(webmention_sender_get((int) $unsupported['id'])['status'] === 'unsupported', 'Missing endpoint was not recorded.');

    webmention_sender_schedule_targets('http://localhost/source', ['https://large.example/no-endpoint'], 1030);
    $largeUnsupported = array_values(array_filter(webmention_sender_list(), static fn(array $item): bool => $item['target_url'] === 'https://large.example/no-endpoint'))[0];
    $largeNoEndpointResponse = static fn(string $url): array => [
        'ok' => true,
        'status' => 200,
        'headers' => [],
        'content_type' => 'text/html',
        'body' => '<p>No endpoint in the bounded prefix</p>',
        'url' => $url,
        'truncated' => true,
        'error' => 'Webmention response is too large.',
    ];
    webmention_sender_deliver((int) $largeUnsupported['id'], $largeNoEndpointResponse, static function (): array {
        throw new RuntimeException('An oversized target without an endpoint reached delivery.');
    }, 1031);
    $largeUnsupportedDelivery = webmention_sender_get((int) $largeUnsupported['id']);
    sender_test_assert(
        $largeUnsupportedDelivery['status'] === 'unsupported'
            && $largeUnsupportedDelivery['last_error'] === 'Webmention response is too large.',
        'A bounded target without a discoverable endpoint remained failed.'
    );

    webmention_sender_schedule_targets('http://localhost/source', ['https://linkedin.example/profile'], 1031);
    $blockedTarget = array_values(array_filter(webmention_sender_list(), static fn(array $item): bool => $item['target_url'] === 'https://linkedin.example/profile'))[0];
    $blockedTargetResponse = static fn(): array => [
        'ok' => false,
        'status' => 999,
        'headers' => [],
        'content_type' => 'text/html',
        'body' => '',
        'error' => 'Destination returned HTTP 999.',
    ];
    webmention_sender_deliver((int) $blockedTarget['id'], $blockedTargetResponse, static function (): array {
        throw new RuntimeException('A blocked target reached delivery.');
    }, 1032);
    $blockedTargetDelivery = webmention_sender_get((int) $blockedTarget['id']);
    sender_test_assert(
        $blockedTargetDelivery['status'] === 'unsupported' && (int) $blockedTargetDelivery['last_http_status'] === 999,
        'A permanent HTTP 999 discovery block remained failed.'
    );

    webmention_sender_schedule_targets('http://localhost/source', ['https://tls-error.example/post'], 1032);
    $tlsTarget = array_values(array_filter(webmention_sender_list(), static fn(array $item): bool => $item['target_url'] === 'https://tls-error.example/post'))[0];
    $tlsErrorResponse = static fn(): array => [
        'ok' => false,
        'status' => 0,
        'headers' => [],
        'content_type' => '',
        'body' => '',
        'error' => 'SSL: certificate subject name does not match target hostname',
    ];
    try {
        webmention_sender_deliver((int) $tlsTarget['id'], $tlsErrorResponse, $poster, 1033);
        throw new RuntimeException('A TLS discovery error was accepted.');
    } catch (RuntimeException) {
    }
    sender_test_assert(
        webmention_sender_get((int) $tlsTarget['id'])['status'] === 'failed',
        'A TLS discovery error was hidden as unsupported.'
    );

    webmention_sender_schedule_targets('http://localhost/source', ['https://gone-target.example/post'], 1031);
    $goneTarget = array_values(array_filter(webmention_sender_list(), static fn(array $item): bool => $item['target_url'] === 'https://gone-target.example/post'))[0];
    $goneTargetResponse = static fn(string $url, string $method, array $form, int $limit): array => [
        'ok' => false, 'status' => 404, 'headers' => [], 'content_type' => 'text/html',
        'body' => '', 'error' => 'Destination returned HTTP 404.',
    ];
    webmention_sender_deliver((int) $goneTarget['id'], $goneTargetResponse, static function (): array {
        throw new RuntimeException('A missing target reached the Webmention endpoint.');
    }, 1032);
    $goneTargetDelivery = webmention_sender_get((int) $goneTarget['id']);
    sender_test_assert(
        $goneTargetDelivery['status'] === 'unsupported' && (int) $goneTargetDelivery['last_http_status'] === 404,
        'A terminally missing target remained a failed retry.'
    );

    webmention_sender_schedule_targets('http://localhost/source', ['https://gone-endpoint.example/post'], 1033);
    $goneEndpoint = array_values(array_filter(webmention_sender_list(), static fn(array $item): bool => $item['target_url'] === 'https://gone-endpoint.example/post'))[0];
    $goneEndpointResponse = static fn(string $url, string $method, array $form, int $limit): array => [
        'ok' => true, 'status' => 200, 'headers' => ['link' => '</webmention>; rel=webmention'],
        'content_type' => 'text/html', 'body' => '', 'url' => $url,
    ];
    webmention_sender_deliver((int) $goneEndpoint['id'], $goneEndpointResponse, static fn(): array => [
        'ok' => false, 'status' => 410, 'error' => 'Destination returned HTTP 410.',
    ], 1034);
    $goneEndpointDelivery = webmention_sender_get((int) $goneEndpoint['id']);
    sender_test_assert(
        $goneEndpointDelivery['status'] === 'unsupported' && (int) $goneEndpointDelivery['last_http_status'] === 410,
        'A terminally removed endpoint remained a failed retry.'
    );

    webmention_sender_schedule_targets('http://localhost/source', ['https://private-endpoint.example/post'], 1035);
    $privateDelivery = array_values(array_filter(webmention_sender_list(), static fn(array $item): bool => $item['target_url'] === 'https://private-endpoint.example/post'))[0];
    $privateEndpointResponse = static fn(string $url, string $method, array $form, int $limit): array => [
        'ok' => true,
        'status' => 200,
        'headers' => ['link' => '<http://127.0.0.1/webmention>; rel=webmention'],
        'content_type' => 'text/html',
        'body' => '',
    ];
    try {
        webmention_sender_deliver((int) $privateDelivery['id'], $privateEndpointResponse, null, 1036);
        throw new RuntimeException('Private Webmention endpoint was contacted.');
    } catch (RuntimeException) {
    }
    sender_test_assert(webmention_sender_get((int) $privateDelivery['id'])['status'] === 'failed', 'Rejected private endpoint was not recorded as failed.');

    sender_test_assert(
        webmention_sender_previous_targets('http://localhost/source') === ['https://target.example/article'],
        'Only a target with a successful delivery was retained for link-removal updates.'
    );

    webmention_sender_schedule_targets('http://localhost/source', ['https://target.example/article'], 1037);
    $failedAfterSuccess = static fn(string $endpoint, array $form): array => [
        'ok' => false, 'status' => 503, 'error' => 'Temporarily unavailable.',
    ];
    try {
        webmention_sender_deliver((int) $delivery['id'], $headerResponse, $failedAfterSuccess, 1038);
        throw new RuntimeException('Failed update was accepted.');
    } catch (RuntimeException) {
    }
    $deliveryAfterFailure = webmention_sender_get((int) $delivery['id']);
    sender_test_assert(
        $deliveryAfterFailure['status'] === 'failed' && (int) $deliveryAfterFailure['delivered_at'] === 1013,
        'A later failure erased the proof of an earlier successful delivery.'
    );
    sender_test_assert((int) plus_database()->query('SELECT COUNT(*) FROM plus_webmention_actionable_failures')->fetchColumn() === 3, 'Current delivery failures were not derived from delivery lifecycle state.');

    $rescheduled = webmention_sender_schedule_content('post', [
        'title' => 'Source', 'slug' => 'source', 'status' => 'published', 'content' => 'No links remain.',
    ], 1040);
    sender_test_assert(count($rescheduled) === 1, 'Link removal rescheduled a target that had never accepted a Webmention.');
    sender_test_assert((int) webmention_sender_get((int) $privateDelivery['id'])['referenced'] === 0, 'Removed failed target remained current.');
    sender_test_assert((int) webmention_sender_get((int) $delivery['id'])['referenced'] === 0, 'Removed delivered target remained current.');
    sender_test_assert((int) plus_database()->query('SELECT COUNT(*) FROM plus_webmention_actionable_failures')->fetchColumn() === 0, 'Removed never-delivered target remained an actionable failure.');
    sender_test_assert(webmention_sender_reconcile_all_references([[
        'type' => 'post',
        'content' => ['title' => 'Source', 'slug' => 'source', 'status' => 'published', 'content' => '[Private](https://private-endpoint.example/post)'],
    ]]) === 1, 'Existing delivery references were not reconciled from current content.');
    sender_test_assert((int) webmention_sender_get((int) $privateDelivery['id'])['referenced'] === 1, 'Current failed target was not restored by reconciliation.');
    sender_test_assert((int) plus_database()->query('SELECT COUNT(*) FROM plus_webmention_actionable_failures')->fetchColumn() === 1, 'Reconciled current failure was not actionable.');
    sender_test_assert(count(webmention_sender_schedule_deleted('post', 'source', 1045)) === 1, 'Deleted source did not notify exactly its previously reached targets.');
    plus_database()->exec('ALTER TABLE plus_jobs RENAME TO plus_jobs_unavailable');
    try {
        webmention_sender_retry((int) $unsupported['id'], 1049);
        throw new RuntimeException('Retry without a queue was accepted.');
    } catch (PDOException) {
    }
    sender_test_assert(webmention_sender_get((int) $unsupported['id'])['status'] === 'unsupported', 'Failed retry left delivery queued without a job.');
    plus_database()->exec('ALTER TABLE plus_jobs_unavailable RENAME TO plus_jobs');
    sender_test_assert(webmention_sender_retry((int) $unsupported['id'], 1050), 'Manual delivery retry failed.');
    sender_test_assert(webmention_sender_get((int) $unsupported['id'])['status'] === 'queued', 'Manual retry did not reset delivery state.');

    $privateResponse = webmention_sender_safe_request('http://127.0.0.1/webmention');
    sender_test_assert(!($privateResponse['ok'] ?? false) && str_contains((string) $privateResponse['error'], 'not public'), 'Private delivery endpoint was not rejected.');

    echo "PASS: Webmention target extraction, discovery, redirects, delivery, updates, retries, and network boundaries\n";
} finally {
    sender_test_remove_tree($root);
}
