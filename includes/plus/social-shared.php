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

// Keep local media references, ordering and the columns used by CMS indexes.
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
    $row['native_hash']=hash('sha256',json_encode($fields,JSON_THROW_ON_ERROR));
    $row['content_text']=$row['spoiler_text']='';
    $local=$fields[2];
    foreach ($local as $i=>$item) unset($local[$i]['alt']);
    $row['media_json']=json_encode($local,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    return $row;
}

function social_expand(PDO $db, array $row): ?array
{
    if (empty($row['native_hash'])) return $row;
    if (!social_shared_owner($db,(int)$row['archive_id'],$row['author_id'])) throw new RuntimeException('Missing shared archive');
    $post=social_body($db,$row['remote_id']);
    $fields=$post ? social_body_fields($row,$post) : null;
    if (!$fields || !hash_equals($row['native_hash'],hash('sha256',json_encode($fields,JSON_THROW_ON_ERROR)))) return null;
    [$row['content_text'],$row['spoiler_text'],$local]=$fields;
    $row['media_json']=json_encode($local,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    return $row;
}

// Called inside the disconnect/account-switch transaction, before the owner changes.
function social_freeze_bodies(PDO $db, int $aid): void
{
    $q=$db->prepare("SELECT * FROM plus_social_statuses WHERE archive_id=? AND native_hash<>''");
    $q->execute([$aid]);
    $save=$db->prepare("UPDATE plus_social_statuses SET content_text=?,spoiler_text=?,media_json=?,native_hash=''
        WHERE archive_id=? AND remote_id=?");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $full=social_expand($db,$row);
        if (!$full) throw new RuntimeException('Pending social projection');
        $save->execute([$full['content_text'],$full['spoiler_text'],$full['media_json'],$aid,$full['remote_id']]);
    }
}
