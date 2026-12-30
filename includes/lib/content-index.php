<?php

declare(strict_types=1);

const PUREBLOG_CONTENT_INDEX_SCHEMA = 1;

function pureblog_content_index_path(): string
{
    return PUREBLOG_DATA_PATH . '/content-index.sqlite';
}

function pureblog_content_index_reset_database(): void
{
    $databases = &$GLOBALS['_pureblog_content_index_databases'];
    if (is_array($databases)) unset($databases[pureblog_content_index_path()]);
}

function pureblog_content_index_database(): PDO
{
    $path = pureblog_content_index_path();
    $databases = &$GLOBALS['_pureblog_content_index_databases'];
    if (!is_array($databases)) $databases = [];
    if (isset($databases[$path])) return $databases[$path];

    if (!is_dir(PUREBLOG_DATA_PATH)
        && !mkdir(PUREBLOG_DATA_PATH, 0700, true)
        && !is_dir(PUREBLOG_DATA_PATH)) {
        throw new RuntimeException('Unable to create the Pure Blog data directory.');
    }
    $database = new PDO('sqlite:' . $path);
    $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $database->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON');
    $database->exec("CREATE TABLE IF NOT EXISTS content_index_meta (
        key TEXT PRIMARY KEY,
        value TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS content_index_entries (
        kind TEXT NOT NULL CHECK(kind IN ('post','page')),
        source TEXT NOT NULL,
        slug TEXT NOT NULL,
        status TEXT NOT NULL,
        timestamp INTEGER NOT NULL DEFAULT 0,
        title TEXT NOT NULL,
        signature TEXT NOT NULL,
        data TEXT NOT NULL,
        PRIMARY KEY(kind, source)
    );
    CREATE INDEX IF NOT EXISTS content_index_slug ON content_index_entries(kind, slug);
    CREATE INDEX IF NOT EXISTS content_index_posts ON content_index_entries(kind, status, timestamp DESC, slug);");
    @chmod($path, 0600);
    return $databases[$path] = $database;
}

function pureblog_content_index_recoverable(Throwable $error): bool
{
    if ($error instanceof JsonException) return true;
    if (!$error instanceof PDOException) return false;
    $message = strtolower($error->getMessage());
    return str_contains($message, 'database disk image is malformed')
        || str_contains($message, 'file is not a database')
        || str_contains($message, 'database corrupt');
}

function pureblog_content_index_recover(Throwable $error): PDO
{
    if (!pureblog_content_index_recoverable($error)) throw $error;
    return pureblog_with_content_mutation_lock(static function () use ($error): PDO {
        pureblog_content_index_reset_database();
        try {
            $database = pureblog_content_index_database();
            if (!$error instanceof JsonException
                && $database->query('PRAGMA quick_check')->fetchColumn() === 'ok'
                && pureblog_content_index_ready($database)) return $database;
        } catch (Throwable $current) {
            if (!pureblog_content_index_recoverable($current)) throw $current;
        }
        pureblog_content_index_reset_database();
        foreach (['', '-wal', '-shm'] as $suffix) @unlink(pureblog_content_index_path() . $suffix);
        pureblog_rebuild_content_index_locked();
        return pureblog_content_index_database();
    });
}

function pureblog_content_index_read(callable $read)
{
    try {
        return $read(pureblog_content_index_ensure());
    } catch (Throwable $error) {
        $database = pureblog_content_index_recover($error);
        return $read($database);
    }
}

function pureblog_content_index_meta(PDO $database, string $key): ?string
{
    $query = $database->prepare('SELECT value FROM content_index_meta WHERE key=?');
    $query->execute([$key]);
    $value = $query->fetchColumn();
    return is_string($value) ? $value : null;
}

function pureblog_content_index_set_meta(PDO $database, string $key, string $value): void
{
    $query = $database->prepare('INSERT INTO content_index_meta(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value');
    $query->execute([$key, $value]);
}

function pureblog_content_index_ready(PDO $database): bool
{
    return pureblog_content_index_meta($database, 'schema') === (string) PUREBLOG_CONTENT_INDEX_SCHEMA
        && pureblog_content_index_meta($database, 'initialized') === '1';
}

function pureblog_content_index_record(string $kind, string $path): array
{
    $parsed = parse_post_file($path);
    $front = $parsed['front_matter'];
    if ($kind === 'post') {
        $date = (string) ($front['date'] ?? '');
        $dateTime = parse_post_datetime_with_timezone($date, load_config());
        $known = ['title', 'slug', 'date', 'status', 'tags', 'description', 'categories'];
        $record = array_merge(array_diff_key($front, array_flip($known)), [
            'title' => $front['title'] ?? 'Untitled',
            'slug' => $front['slug'] ?? '',
            'date' => $date,
            'timestamp' => $dateTime ? $dateTime->getTimestamp() : 0,
            'status' => $front['status'] ?? 'draft',
            'tags' => $front['tags'] ?? [],
            'description' => $front['description'] ?? '',
            'content' => $parsed['content'],
        ]);
    } else {
        $known = ['title', 'slug', 'status', 'description', 'include_in_nav', 'categories'];
        $record = array_merge(array_diff_key($front, array_flip($known)), [
            'title' => $front['title'] ?? 'Untitled',
            'slug' => $front['slug'] ?? '',
            'status' => $front['status'] ?? 'draft',
            'description' => $front['description'] ?? '',
            'include_in_nav' => $front['include_in_nav'] ?? true,
            'content' => $parsed['content'],
        ]);
    }
    $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $record['content_signature'] = hash('sha256', $kind . "\0" . basename($path) . "\0" . $json);
    return $record;
}

function pureblog_content_index_write_record(PDO $database, string $kind, string $path): void
{
    $record = pureblog_content_index_record($kind, $path);
    $source = basename($path);
    $query = $database->prepare('INSERT INTO content_index_entries(kind,source,slug,status,timestamp,title,signature,data)
        VALUES(?,?,?,?,?,?,?,?)
        ON CONFLICT(kind,source) DO UPDATE SET slug=excluded.slug,status=excluded.status,timestamp=excluded.timestamp,
            title=excluded.title,signature=excluded.signature,data=excluded.data');
    $query->execute([
        $kind,
        $source,
        (string) ($record['slug'] ?? ''),
        (string) ($record['status'] ?? 'draft'),
        (int) ($record['timestamp'] ?? 0),
        (string) ($record['title'] ?? 'Untitled'),
        $record['content_signature'],
        json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    ]);
}

function pureblog_content_index_refresh_generation(PDO $database): string
{
    $hash = hash_init('sha256');
    foreach ($database->query('SELECT kind,source,signature FROM content_index_entries ORDER BY kind,source') as $row) {
        hash_update($hash, $row['kind'] . "\0" . $row['source'] . "\0" . $row['signature'] . "\n");
    }
    $generation = hash_final($hash);
    pureblog_content_index_set_meta($database, 'generation', $generation);
    return $generation;
}

function pureblog_rebuild_content_index_locked(): string
{
    $database = pureblog_content_index_database();
    $database->exec('BEGIN IMMEDIATE');
    try {
        $database->exec('DELETE FROM content_index_entries');
        foreach ([
            'post' => PUREBLOG_POSTS_PATH,
            'page' => PUREBLOG_PAGES_PATH,
        ] as $kind => $directory) {
            if (!is_dir($directory)) continue;
            foreach (glob($directory . '/*.md') ?: [] as $path) {
                pureblog_content_index_write_record($database, $kind, $path);
            }
        }
        pureblog_content_index_set_meta($database, 'schema', (string) PUREBLOG_CONTENT_INDEX_SCHEMA);
        pureblog_content_index_set_meta($database, 'initialized', '1');
        $generation = pureblog_content_index_refresh_generation($database);
        $database->exec('COMMIT');
        return $generation;
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
}

function rebuild_content_index(): string
{
    return pureblog_with_content_mutation_lock(static fn(): string => pureblog_rebuild_content_index_locked());
}

function pureblog_content_index_ensure(): PDO
{
    try {
        $database = pureblog_content_index_database();
        if (pureblog_content_index_ready($database)) return $database;
    } catch (Throwable $error) {
        return pureblog_content_index_recover($error);
    }
    pureblog_with_content_mutation_lock(static function () use ($database): void {
        if (!pureblog_content_index_ready($database)) pureblog_rebuild_content_index_locked();
    });
    return $database;
}

function pureblog_content_index_generation(): string
{
    return pureblog_content_index_read(static fn(PDO $database): string =>
        pureblog_content_index_meta($database, 'generation') ?? pureblog_content_index_refresh_generation($database)
    );
}

function pureblog_content_index_prepare_mutation(): void
{
    $database = pureblog_content_index_ensure();
    pureblog_content_index_set_meta($database, 'initialized', '0');
}

function pureblog_content_index_upsert(string $kind, string $path, ?string $oldSource = null): void
{
    $database = pureblog_content_index_database();
    $database->exec('BEGIN IMMEDIATE');
    try {
        if ($oldSource !== null && $oldSource !== '' && $oldSource !== basename($path)) {
            $delete = $database->prepare('DELETE FROM content_index_entries WHERE kind=? AND source=?');
            $delete->execute([$kind, $oldSource]);
        }
        pureblog_content_index_write_record($database, $kind, $path);
        pureblog_content_index_refresh_generation($database);
        pureblog_content_index_set_meta($database, 'schema', (string) PUREBLOG_CONTENT_INDEX_SCHEMA);
        pureblog_content_index_set_meta($database, 'initialized', '1');
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        if ($database->inTransaction()) $database->rollBack();
        if (pureblog_content_index_recoverable($error)) {
            pureblog_content_index_recover($error);
            return;
        }
        throw $error;
    }
}

function pureblog_content_index_delete(string $kind, string $slug): void
{
    $database = pureblog_content_index_database();
    $database->exec('BEGIN IMMEDIATE');
    try {
        $delete = $database->prepare('DELETE FROM content_index_entries WHERE kind=? AND slug=?');
        $delete->execute([$kind, $slug]);
        pureblog_content_index_refresh_generation($database);
        pureblog_content_index_set_meta($database, 'schema', (string) PUREBLOG_CONTENT_INDEX_SCHEMA);
        pureblog_content_index_set_meta($database, 'initialized', '1');
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        if ($database->inTransaction()) $database->rollBack();
        if (pureblog_content_index_recoverable($error)) {
            pureblog_content_index_recover($error);
            return;
        }
        throw $error;
    }
}

function pureblog_content_index_rows(string $kind, bool $includeDrafts): array
{
    return pureblog_content_index_read(static function (PDO $database) use ($kind, $includeDrafts): array {
        $where = $includeDrafts ? 'kind=?' : "kind=? AND status='published'";
        $order = $kind === 'post' ? 'timestamp DESC, slug' : 'title COLLATE NOCASE, slug';
        $query = $database->prepare('SELECT source,data FROM content_index_entries WHERE ' . $where . ' ORDER BY ' . $order);
        $query->execute([$kind]);
        $root = $kind === 'post' ? PUREBLOG_POSTS_PATH : PUREBLOG_PAGES_PATH;
        $records = [];
        foreach ($query as $row) {
            $record = json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR);
            $record['path'] = $root . '/' . $row['source'];
            $records[] = $record;
        }
        return $records;
    });
}

function pureblog_content_index_by_slug(string $kind, string $slug, bool $includeDrafts): ?array
{
    return pureblog_content_index_read(static function (PDO $database) use ($kind, $slug, $includeDrafts): ?array {
        $sql = 'SELECT source,data FROM content_index_entries WHERE kind=? AND slug=?' . ($includeDrafts ? '' : " AND status='published'") .
            ($kind === 'post' ? ' ORDER BY timestamp DESC, source LIMIT 1' : ' ORDER BY source LIMIT 1');
        $query = $database->prepare($sql);
        $query->execute([$kind, $slug]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return null;
        $record = json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR);
        $root = $kind === 'post' ? PUREBLOG_POSTS_PATH : PUREBLOG_PAGES_PATH;
        $record['path'] = $root . '/' . $row['source'];
        return $record;
    });
}

function pureblog_content_index_unique_slug(string $slug): bool
{
    return pureblog_content_index_read(static function (PDO $database) use ($slug): bool {
        $query = $database->prepare('SELECT count(*) FROM content_index_entries WHERE slug=?');
        $query->execute([$slug]);
        return (int) $query->fetchColumn() === 1;
    });
}

function pureblog_content_index_published_slug_exists(string $slug): bool
{
    if ($slug === '') return false;
    return pureblog_content_index_read(static function (PDO $database) use ($slug): bool {
        $query = $database->prepare("SELECT 1 FROM content_index_entries WHERE slug=? AND status='published' LIMIT 1");
        $query->execute([$slug]);
        return $query->fetchColumn() !== false;
    });
}
