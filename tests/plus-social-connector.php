<?php

declare(strict_types=1);

function social_statuses(): array {
    $db=plus_database();
    $rows=[];
    foreach ($db->query('SELECT * FROM plus_social_statuses')->fetchAll() as $ref) {
        if ($row=social_expand($db,$ref)) $rows[]=$row;
    }
    usort($rows,static fn($a,$b)=>$b['published_at']<=>$a['published_at']);
    return $rows;
}

function social_test_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function social_test_remove_tree(string $path): void
{
    if (!is_dir($path)) return;
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($path);
}

$root = sys_get_temp_dir() . '/pureblog-social-' . bin2hex(random_bytes(8));
define('PUREBLOG_PLUS_DATA_PATH', $root . '/plus');
$requests = [];
putenv('PUREBLOG_GTS_LIGHT_ORIGIN=https://example.social');
$revokeFails = false;

try {
    require dirname(__DIR__) . '/functions.php';
    $legacyDatabase = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $legacyDatabase->exec('CREATE TABLE plus_social_connection (id INTEGER PRIMARY KEY,public_enabled INTEGER NOT NULL DEFAULT 0,updated_at INTEGER NOT NULL)');
    $legacyDatabase->exec('INSERT INTO plus_social_connection (id,public_enabled,updated_at) VALUES (1,1,1000)');
    ($GLOBALS['_pureblog_plus_migrations']['0011_social_announcement_template'])($legacyDatabase);
    social_test_assert(
        $legacyDatabase->query('SELECT announcement_template FROM plus_social_connection WHERE id=1')->fetchColumn() === '',
        'Existing social settings did not inherit the default announcement template during migration.'
    );
    $authorshipDatabase = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $authorshipDatabase->exec("CREATE TABLE plus_social_archives (id INTEGER PRIMARY KEY,account_id TEXT NOT NULL);INSERT INTO plus_social_archives VALUES (7,'account-7')");
    $authorshipDatabase->exec("CREATE TABLE plus_social_statuses (archive_id INTEGER NOT NULL,remote_id TEXT NOT NULL,PRIMARY KEY(archive_id,remote_id));INSERT INTO plus_social_statuses VALUES (7,'status-7')");
    ($GLOBALS['_pureblog_plus_migrations']['0014_social_status_authorship'])($authorshipDatabase);
    social_test_assert(
        $authorshipDatabase->query("SELECT author_id FROM plus_social_statuses WHERE remote_id='status-7'")->fetchColumn() === 'account-7',
        'Existing account-scoped statuses did not inherit their canonical archive author.'
    );
    $GLOBALS['_pureblog_social_public_ips'] = static fn(string $host): array => ['203.0.113.10'];
    $GLOBALS['_pureblog_social_media_archiver'] = static function (string $url): string {
        if (str_contains($url, 'broken')) throw new RuntimeException('Synthetic archive failure.');
        return 'https://blog.example/content/media/social/' . hash('sha256', $url) . '.jpg';
    };
    $GLOBALS['_pureblog_social_requester'] = static function (string $method, string $url, array $options) use (&$requests, &$revokeFails): array {
        $requests[] = [$method, $url, $options];
        $payload = [];
        if (str_ends_with($url, '/api/v1/apps')) {
            $payload = ['client_id' => 'client-id', 'client_secret' => 'client-secret'];
        } elseif (str_ends_with($url, '/oauth/token')) {
            $payload = ['access_token' => 'access-token'];
        } elseif (str_ends_with($url, '/oauth/revoke')) {
            if ($revokeFails) return ['ok' => false, 'status' => 503, 'body' => '{}', 'headers' => [], 'error' => 'Synthetic revoke failure'];
            $payload = [];
        } elseif (str_ends_with($url, '/api/v1/accounts/verify_credentials')) {
            $payload = ['id' => 'account-1', 'acct' => 'rene@example.social', 'url' => 'https://example.social/@rene'];
        } elseif (str_contains($url, '/api/v1/statuses/announcement-1') && $method === 'DELETE') {
            $payload = ['id' => 'announcement-1'];
        } elseif (str_ends_with($url, '/api/v1/statuses') && $method === 'POST') {
            $payload = ['id' => 'announcement-new', 'url' => 'https://example.social/@rene/announcement-new'];
        } elseif (str_contains($url, '/api/v1/statuses/announcement-new') && $method === 'PUT') {
            $payload = ['id' => 'announcement-new', 'url' => 'https://example.social/@rene/announcement-new'];
        } else {
            return ['ok' => false, 'status' => 404, 'body' => '{}', 'headers' => [], 'error' => 'Unexpected request'];
        }
        return ['ok' => true, 'status' => 200, 'body' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'headers' => [], 'error' => ''];
    };

    social_test_assert(plus_has_capability('social.connector', 1, 0), 'Social capability missing.');
    $authorization = social_begin_connection();
    parse_str((string) parse_url($authorization, PHP_URL_QUERY), $authorizationQuery);
    social_test_assert(($authorizationQuery['state'] ?? '') !== '', 'OAuth state missing.');
    try {
        social_complete_connection('code', 'wrong-state');
        throw new RuntimeException('Invalid OAuth state was accepted.');
    } catch (RuntimeException $error) {
        social_test_assert(str_contains($error->getMessage(), 'missing or expired'), 'Unexpected OAuth state error.');
    }
    $connection = social_complete_connection('code', (string) $authorizationQuery['state']);
    social_test_assert(social_connected($connection), 'OAuth connection was not persisted.');
    social_test_assert(count(social_syndication_targets()) === 1, 'Connected account was not advertised as a syndication target.');
    $replacementAuthorization = social_begin_connection(900);
    parse_str((string) parse_url($replacementAuthorization, PHP_URL_QUERY), $replacementQuery);
    social_test_assert(social_connected(), 'Starting a replacement discarded the active connection.');
    try {
        social_complete_connection('replacement-code', 'wrong-state', 901);
        throw new RuntimeException('Invalid replacement OAuth state was accepted.');
    } catch (RuntimeException $error) {
        social_test_assert(str_contains($error->getMessage(), 'missing or expired'), 'Unexpected replacement OAuth state error.');
    }
    social_test_assert(social_connected(), 'Failed replacement discarded the active connection.');
    $connection = social_complete_connection('replacement-code', (string) ($replacementQuery['state'] ?? ''), 902);
    social_test_assert(social_connected($connection), 'Validated replacement connection was not activated.');
    $staleRequestCount = count($requests);
    ($GLOBALS['_pureblog_plus_job_handlers']['social.announce'])([
        'slug' => 'stale-post', 'action' => 'publish', 'archive_id' => social_active_archive_id() + 1,
    ]);
    social_test_assert(count($requests) === $staleRequestCount, 'A stale account-bound announcement job reached the API.');

    try {
        social_api_request('GET', '/api/v1/accounts/verify_credentials', [], ['instance_url' => 'https://other.invalid']);
        throw new RuntimeException('Alternate server accepted.');
    } catch (RuntimeException $error) {
        social_test_assert(str_contains($error->getMessage(), 'configured GTS Light'), 'Wrong origin guard.');
    }
    putenv('PUREBLOG_SOCIAL_EVENT_MODE=1');
    $first = str_repeat('D', 26);
    $second = str_repeat('E', 26);
    $status = ['id' => $first, 'account' => ['id' => 'account-1'], 'visibility' => 'public',
        'url' => 'https://example.social/@rene/' . $first, 'created_at' => '2026-11-15T10:00:00Z',
        'content' => '<p>First<br>status</p>', 'media_attachments' => [['type' => 'image', 'url' => 'https://media.example/one.jpg']]];
    $other = ['id' => $second, 'url' => 'https://example.social/@rene/' . $second,
        'created_at' => '2026-11-15T09:00:00Z', 'visibility' => 'unlisted', 'media_attachments' => []] + $status;
    $send = static fn(array $posts): array => social_apply_events(['account' => 'account-1', 'posts' => $posts]);
    social_test_assert($send([$first => $status, $second => $other])['updated'] === 2, 'Initial event count.');
    $broken = $status;
    $broken['media_attachments'][0]['url'] = 'https://media.example/broken.jpg';
    try {
        $send([$first => $broken]);
        throw new RuntimeException('Incomplete media acknowledged.');
    } catch (RuntimeException $error) {
        social_test_assert(str_contains($error->getMessage(), 'Incomplete Plus media'), 'Media failure must remain retryable.');
    }
    $statuses = social_statuses();
    social_test_assert(count($statuses) === 2, 'Public projection contains the wrong statuses.');
    social_test_assert(array_unique(array_column($statuses, 'author_id')) === ['account-1'], 'A foreign or unattributed status entered the personal archive.');
    social_test_assert($statuses[0]['content_text'] === "First\nstatus", 'Remote HTML was not reduced to safe text.');
    social_test_assert(str_contains($statuses[0]['media_json'], 'blog.example/content/media/social'), 'Archived media URL was not retained.');
    $archivedMedia = json_decode((string) $statuses[0]['media_json'], true);
    social_test_assert(social_media_is_referenced((string) $archivedMedia[0]['url']), 'Social projection did not protect archived media from deletion.');
    social_test_assert($statuses[1]['media_json'] === '[]', 'A media failure removed its status or retained the remote URL.');
    plus_database()->prepare('INSERT INTO plus_social_media (archive_id,remote_url,local_url,created_at) VALUES (?,?,?,?)')
        ->execute([social_active_archive_id(), 'https://media.example/stale.jpg', 'https://blog.example/content/media/social/stale.jpg', 1000]);

    $syncCount = static fn(): int => (int) plus_database()->query("SELECT COUNT(*) FROM plus_jobs WHERE type='social.sync'")->fetchColumn();
    $before = $syncCount();
    social_test_assert($before > 0, 'Connection did not request initial reconciliation.');
    putenv('PUREBLOG_SOCIAL_EVENT_MODE=1');
    $requestCount = count($requests);
    $GLOBALS['_pureblog_social_reconcile'] = static fn(array $connection): int => $connection['account_id'] === 'account-1' ? 7 : 0;
    social_test_assert(social_sync() === 7 && count($requests) === $requestCount && count(social_statuses()) === 2, 'Event repair must use the owner without destructive polling.');
    unset($GLOBALS['_pureblog_social_reconcile']);
    social_test_assert($syncCount() === $before, 'Event mode scheduled another poll.');
    $edit = ['content' => 'Edited status', 'media_attachments' => []] + $status;
    try {
        $send([$first => $edit, 'invalid' => null]);
        throw new RuntimeException('Invalid status accepted.');
    } catch (RuntimeException $error) {
        social_test_assert($error->getMessage() === 'Invalid status identity', 'Unexpected batch failure.');
    }
    social_test_assert((int) plus_database()->query('SELECT COUNT(*) FROM plus_social_media')->fetchColumn() === 0, 'Partial batch left stale media.');
    social_test_assert($send([$first => $edit, $second => null])['updated'] === 1, 'Replay duplicated edits or missed withdrawal.');
    $statuses = social_statuses();
    social_test_assert(count($statuses) === 1 && $statuses[0]['content_text'] === 'Edited status', 'Remote updates and deletions were not reconciled.');
    social_test_assert((int) plus_database()->query('SELECT COUNT(*) FROM plus_social_media')->fetchColumn() === 0, 'Unreferenced social media mapping was not evicted.');

    $announcementRequestCount = count($requests);
    social_publish_announcement('new-post', 'New post', null, null, 1300);
    $announcement = social_announcement_record('new-post');
    social_test_assert($announcement !== null && $announcement['remote_id'] === 'announcement-new', 'Blog announcement was not mapped.');
    social_test_assert(
        ($requests[array_key_last($requests)][2]['form']['status'] ?? '') === "New post\n\nhttp://localhost/new-post",
        'Default blog announcement template changed.'
    );
    social_test_assert(count($requests) === $announcementRequestCount + 1 && ($requests[array_key_last($requests)][2]['idempotency_key'] ?? '') !== '', 'Announcement creation was not idempotent at the API boundary.');
    social_publish_announcement('new-post', 'New post', $announcement, null, 1301);
    social_test_assert(count($requests) === $announcementRequestCount + 1, 'Unchanged announcement was sent twice.');
    social_set_settings("New on the blog: {title}\n{url}\nComments welcome.", 1302);
    social_test_assert(social_announcement_template() === "New on the blog: {title}\n{url}\nComments welcome.", 'Announcement template setting was not persisted.');
    social_publish_announcement('new-post', 'Renamed post', $announcement, null, 1303);
    social_test_assert(
        count($requests) === $announcementRequestCount + 2
        && $requests[array_key_last($requests)][0] === 'PUT'
        && ($requests[array_key_last($requests)][2]['form']['status'] ?? '') === "New on the blog: Renamed post\nhttp://localhost/new-post\nComments welcome.",
        'Changed announcement template was not rendered and updated in place.'
    );
    social_set_settings('', 1304);
    social_test_assert(social_configured_announcement_template() === '', 'Empty announcement template was duplicated into persisted settings.');
    social_test_assert(social_announcement_template() === social_default_announcement_template(), 'Empty announcement template did not inherit the default.');
    foreach ([['Only {title}', 'must contain'], ['{title} {unknown} {url}', 'unknown placeholder']] as [$invalidTemplate, $expectedError]) {
        try {
            social_validate_announcement_template($invalidTemplate);
            throw new RuntimeException('Invalid announcement template was accepted.');
        } catch (InvalidArgumentException $error) {
            social_test_assert(str_contains($error->getMessage(), $expectedError), 'Unexpected announcement template validation error.');
        }
    }
    social_set_settings('Frisch im #Blog: {title} {url}', 1305);
    social_publish_announcement('note-post', 'Old helper title', null, null, 1306);
    $noteAnnouncement = social_announcement_record('note-post');
    $noteRequestCount = count($requests);
    social_publish_announcement('note-post', '', $noteAnnouncement, null, 1307);
    social_test_assert(
        count($requests) === $noteRequestCount + 1
        && $requests[array_key_last($requests)][0] === 'PUT'
        && ($requests[array_key_last($requests)][2]['form']['status'] ?? '') === 'Frisch im #Blog: http://localhost/note-post',
        'The existing note status was not updated to a short blog announcement.'
    );
    social_publish_announcement('note-post', '', social_announcement_record('note-post'), null, 1308);
    social_test_assert(count($requests) === $noteRequestCount + 1, 'An unchanged note announcement was sent twice.');

    plus_database()->prepare('INSERT INTO plus_social_announcements (archive_id,post_slug,remote_id,remote_url,content_hash,updated_at) VALUES (?,?,?,?,?,?)')
        ->execute([social_active_archive_id(), 'post', 'announcement-1', 'https://example.social/@rene/announcement-1', 'hash', 1300]);
    social_run_announcement('post', 'delete', 1301, social_active_archive_id());
    social_test_assert(social_announcement_record('post') === null, 'Deleted announcement mapping remains.');

    $db=plus_database();
    $db->exec('CREATE TABLE archive(singleton INTEGER,archive_id INTEGER,metadata TEXT); CREATE TABLE posts(id TEXT PRIMARY KEY,body TEXT)');
    $db->prepare('INSERT INTO archive VALUES(1,?,?)')->execute([social_active_archive_id(),json_encode(['account'=>['id'=>'account-1']])]);
    $body=['media'=>[]]+$edit;
    $put=$db->prepare('INSERT OR REPLACE INTO posts VALUES(?,?)');
    $put->execute([$first,json_encode($body)]);
    social_test_assert($send([$first=>$edit])['updated']===1 && !$send([$first=>$edit])['updated'],'Shared replay failed');
    social_test_assert($db->query('SELECT snapshot FROM plus_social_statuses')->fetchColumn()==='' &&
        social_statuses()[0]['content_text']==='Edited status','Failed to read canonical body');
    $body['content']='<p>Current</p>';
    $put->execute([$first,json_encode($body)]);
    social_test_assert(social_statuses()===[],'Stale revision mixed with new content');
    social_test_assert($send([$first=>$body])['updated']===1,'Missing edit');
    $db->exec('DELETE FROM posts');
    social_test_assert(social_statuses()===[],'Withdrawn post leaked');
    $put->execute([$first,json_encode($body)]);
    $revokeFails = true;
    social_disconnect(1400);
    $db->exec('DROP TABLE posts; DROP TABLE archive');
    social_test_assert(social_statuses()[0]['content_text']==='Current','Frozen snapshot depends on live data');
    $requestCount = count($requests);
    social_test_assert(!social_connected(), 'Disconnect retained active credentials.');
    social_test_assert(count(social_statuses()) === 1, 'Disconnect removed the frozen projection.');
    social_test_assert(social_sync() === 0 && count($requests) === $requestCount, 'Disconnected archive continued polling.');
    social_test_assert((int) plus_database()->query('SELECT COUNT(*) FROM plus_social_revocations')->fetchColumn() === 1, 'Failed token revocation was discarded.');
    $revokeFails = false;
    $revocationId = (int) plus_database()->query('SELECT id FROM plus_social_revocations')->fetchColumn();
    social_retry_revocation($revocationId);
    social_test_assert((int) plus_database()->query('SELECT COUNT(*) FROM plus_social_revocations')->fetchColumn() === 0, 'Deferred token revocation did not complete.');

    $reconnectAuthorization = social_begin_connection(1600);
    parse_str((string) parse_url($reconnectAuthorization, PHP_URL_QUERY), $reconnectQuery);
    $reconnected = social_complete_connection('reconnect-code', (string) ($reconnectQuery['state'] ?? ''), 1601);
    social_test_assert(social_connected($reconnected), 'Reconnect did not restore an active account.');
    social_test_assert(count(social_statuses()) === 1, 'Reconnect removed the frozen projection.');
    social_test_assert(social_active_archive_id() > 0, 'Reconnected account has no archive.');

    $eventId = str_repeat('B', 26);
    $batch = ['account' => 'account-1', 'posts' => [$eventId => [
        'id' => $eventId, 'account' => ['id' => 'account-1'], 'visibility' => 'public',
        'url' => 'https://example.social/@rene/' . $eventId, 'content' => 'Own photo reply',
        'in_reply_to_id' => '102', 'in_reply_to_account_id' => 'account-1',
        'created_at' => '2026-11-15T12:00:00Z',
    ]]];
    putenv('PUREBLOG_SOCIAL_EVENT_MODE=1');
    social_test_assert(social_apply_events($batch)['updated'] === 0, 'Unverified reply was imported.');
    $batch['approved'] = [$eventId => true];
    social_test_assert(social_apply_events($batch)['updated'] === 1, 'Verified reply was lost.');
    social_test_assert(social_apply_events($batch)['updated'] === 0, 'Replay should be idempotent.');
    putenv('PUREBLOG_SOCIAL_EVENT_MODE');
    try {
        social_sync();
        throw new RuntimeException('Standalone polling replaced the event archive.');
    } catch (RuntimeException $error) {
        social_test_assert(str_contains($error->getMessage(), 'event worker'), 'Unexpected event guard failure.');
    }
    social_test_assert(count(social_statuses()) === 2, 'Event projection changed without its owner.');
    putenv('PUREBLOG_SOCIAL_EVENT_MODE=1');
    $batch['posts'][$eventId]['visibility'] = 'private';
    social_test_assert(social_apply_events($batch)['updated'] === 1 && count(social_statuses()) === 1, 'Private edit was retained.');
    putenv('PUREBLOG_SOCIAL_EVENT_MODE');

    echo "PASS: social OAuth state, one-account connection, GTS Light events, media isolation, projection updates, announcement deletion, frozen disconnect and reconnect\n";
} finally {
    unset($GLOBALS['_pureblog_social_public_ips'], $GLOBALS['_pureblog_social_media_archiver'], $GLOBALS['_pureblog_social_requester']);
    social_test_remove_tree($root);
}
