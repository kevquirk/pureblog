<?php
declare(strict_types=1);

plus_register_migration('0018_social_projection', static function (PDO $db): void {
    $db->exec("ALTER TABLE plus_social_statuses ADD COLUMN native_hash TEXT NOT NULL DEFAULT ''");
});

// Only the native archive's owner can reference its bodies. Other accounts,
// disconnected snapshots and unlisted roots retain standalone CMS records.
function social_shared_owner(PDO $db, int $aid, string $owner): bool
{
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='archive'")->fetchColumn()) return false;
    $q=$db->prepare("SELECT json_extract(metadata,'$.account.id') FROM archive WHERE singleton=1 AND archive_id=?");
    $q->execute([$aid]);
    $account=$q->fetchColumn();
    if ($account===false) return false;
    if ($account!==$owner) throw new RuntimeException('Unexpected shared archive owner');
    return true;
}

function social_body(PDO $db, string $id): ?array
{
    $q=$db->prepare('SELECT body FROM posts WHERE id=?');
    $q->execute([$id]);
    $body=$q->fetchColumn();
    if ($body===false) return null;
    $post=json_decode($body,true,512,JSON_THROW_ON_ERROR);
    if (($post['id'] ?? null)!==$id) throw new RuntimeException('Unexpected shared post');
    return $post;
}

// Keep local media references in their original order.
// The digest prevents combining an edited body with the preceding media mapping.
function social_body_fields(array $row, array $post): ?array
{
    if ($row['url']!==$post['url'] || $row['visibility']!==($post['visibility'] ?? 'public') ||
        $row['published_at']!==$post['created_at'] || $row['edited_at']!==($post['edited_at'] ?? '')) return null;
    $local=json_decode($row['media_json'],true,512,JSON_THROW_ON_ERROR);
    $media=$post['media'];
    if (!empty($post['in_reply_to_id']) && count($media)!==count($local)) {
        $media=array_values(array_filter($media,static fn($m)=>$m['type']==='image'));
    }
    if (count($media)!==count($local)) return null;
    foreach ($local as $i=>$item) {
        if ($media[$i]['type']!==$item['type']) return null;
        $local[$i]['alt']=$media[$i]['description'] ?? '';
    }
    return [social_plain_text($post['content']),$post['spoiler_text'] ?? '',$local,array_column($media,'url')];
}

function social_compact(array $row, array $post): array
{
    $fields=social_body_fields($row,$post);
    if (!$fields || $fields[0]!==$row['content_text'] || $fields[1]!==$row['spoiler_text'] ||
        $fields[2]!==json_decode($row['media_json'],true,512,JSON_THROW_ON_ERROR)) {
        throw new RuntimeException('Social projection does not match archive '.$row['remote_id']);
    }
    $row['native_hash']=social_digest($fields,$row);
    $row['content_text']=$row['spoiler_text']='';
    $local=$fields[2];
    foreach ($local as $i=>$item) unset($local[$i]['alt']);
    $row['media_json']=json_encode($local,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    return social_reference($row);
}

function social_digest(array $fields, array $row): string
{
    return hash('sha256',json_encode([$fields,$row['url'],$row['visibility'],$row['published_at'],
        $row['edited_at'],$row['author_id']],JSON_THROW_ON_ERROR));
}

// A disconnected account or a CMS-only post needs an independent body.
function social_reference(array $row): array
{
    $ref=array_intersect_key($row,array_flip(['archive_id','remote_id','uri','media_json','native_hash']));
    $ref['snapshot']=$row['native_hash']==='' ? json_encode(array_diff_key($row,$ref,['updated_at'=>true]),JSON_THROW_ON_ERROR) : '';
    return $ref;
}

function social_write_reference(PDO $db, array $ref, int $at): void
{
    $db->prepare('INSERT INTO plus_social_statuses (archive_id,remote_id,uri,media_json,native_hash,snapshot,updated_at)
        VALUES(?,?,?,?,?,?,?) ON CONFLICT(archive_id,remote_id) DO UPDATE SET uri=excluded.uri,
        media_json=excluded.media_json,native_hash=excluded.native_hash,snapshot=excluded.snapshot,updated_at=excluded.updated_at')
        ->execute([$ref['archive_id'],$ref['remote_id'],$ref['uri'],$ref['media_json'],$ref['native_hash'],$ref['snapshot'],$at]);
}

function social_expand(PDO $db, array $row): ?array
{
    $snapshot=$row['snapshot'];
    unset($row['snapshot']);
    if ($row['native_hash']==='') return $row+json_decode($snapshot,true,512,JSON_THROW_ON_ERROR);
    $query=$db->prepare('SELECT p.body,a.account_id FROM posts p JOIN archive n ON n.singleton=1
        JOIN plus_social_archives a ON a.id=n.archive_id AND a.account_id=json_extract(n.metadata,\'$.account.id\')
        WHERE p.id=? AND n.archive_id=?');
    $query->execute([$row['remote_id'],$row['archive_id']]);
    $record=$query->fetch(PDO::FETCH_ASSOC);
    if (!$record) return null;
    $post=json_decode($record['body'],true,512,JSON_THROW_ON_ERROR);
    if ($post['id']!==$row['remote_id']) throw new RuntimeException('Unexpected shared post');
    $row+=['author_id'=>$record['account_id'],'url'=>$post['url'],'visibility'=>$post['visibility'] ?? 'public',
        'published_at'=>$post['created_at'],'edited_at'=>$post['edited_at'] ?? ''];
    $fields=social_body_fields($row,$post);
    if (!$fields || !hash_equals($row['native_hash'],social_digest($fields,$row))) return null;
    [$row['content_text'],$row['spoiler_text'],$local]=$fields;
    $row['media_json']=json_encode($local,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    return $row;
}

function social_freeze_bodies(PDO $db, int $aid): void
{
    $q=$db->prepare("SELECT * FROM plus_social_statuses WHERE archive_id=? AND native_hash<>''");
    $q->execute([$aid]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $full=social_expand($db,$row);
        if (!$full) throw new RuntimeException('Pending social projection');
        $full['native_hash']='';
        social_write_reference($db,social_reference($full),$row['updated_at']);
    }
}

plus_register_migration('0019_social_references', static function (PDO $db): void {
    $db->exec("ALTER TABLE plus_social_statuses RENAME TO previous_statuses;
        CREATE TABLE plus_social_statuses(
          archive_id INTEGER NOT NULL,remote_id TEXT NOT NULL,uri TEXT NOT NULL,
          media_json TEXT NOT NULL,native_hash TEXT NOT NULL,snapshot TEXT NOT NULL,updated_at INTEGER NOT NULL,
          PRIMARY KEY(archive_id,remote_id),CHECK((native_hash='')<>(snapshot='')))");
    $load=$db->prepare('SELECT * FROM plus_social_statuses WHERE archive_id=? AND remote_id=?');
    foreach ($db->query('SELECT * FROM previous_statuses')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['native_hash']!=='') {
            $post=social_body($db,$row['remote_id']);
            $fields=$post ? social_body_fields($row,$post) : null;
            if (!$fields || !hash_equals($row['native_hash'],hash('sha256',json_encode($fields,JSON_THROW_ON_ERROR)))) {
                throw new RuntimeException('Pending Social update before migration');
            }
            [$row['content_text'],$row['spoiler_text'],$local]=$fields;
            $row['media_json']=json_encode($local,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $ref=social_compact($row,$post);
            $row['native_hash']=$ref['native_hash'];
        } else $ref=social_reference($row);
        social_write_reference($db,$ref,$row['updated_at']);
        $load->execute([$row['archive_id'],$row['remote_id']]);
        $restored=social_expand($db,$load->fetch(PDO::FETCH_ASSOC));
        $load->closeCursor();
        if (!$restored || array_diff_assoc($row,$restored)) throw new RuntimeException('Lossy Social migration');
    }
    $db->exec('DROP TABLE previous_statuses; ALTER TABLE plus_social_connection DROP COLUMN public_enabled');
});
