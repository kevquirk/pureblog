<?php
declare(strict_types=1);

// The CMS owns the archive identity, media storage and gallery classifications.
// Return changed rows, affected gallery assets and whether old media may be released.
function social_apply_status(
    PDO $db, array $archive, string $id, ?array $post,
    bool $reply = false
): array {
    $aid=(int)$archive['id'];
    $owner=$archive['account_id'];
    if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D',$id) || $aid<1 || !$owner ||
        ($post!==null && (($post['id'] ?? '')!==$id || ($post['account']['id'] ?? '')!==$owner))) {
        throw new RuntimeException('Invalid status identity');
    }
    $row=static function(string $sql,array $args) use ($db) {
        $s=$db->prepare($sql);
        $s->execute($args);
        return $s->fetch(PDO::FETCH_ASSOC);
    };
    $args=[$aid,$id];
    $old=$row('SELECT * FROM plus_social_statuses WHERE archive_id=? AND remote_id=?',$args);
    $next=null;
    if ($post && empty($post['local_only']) && in_array($post['visibility'] ?? '',['public','unlisted'],true) &&
        (empty($post['in_reply_to_id']) || ($reply && $post['visibility']==='public' &&
            ($post['in_reply_to_account_id'] ?? '')===$owner && empty($post['sensitive']) &&
            empty($post['local_only']) && empty($post['spoiler_text']))) && empty($post['reblog']) &&
        !$row('SELECT 1 FROM plus_social_announcements WHERE archive_id=? AND remote_id=?',$args)) {
        $url=social_https_url($post['url'] ?? '');
        if (!$url || !isset($post['content'],$post['created_at'])) throw new RuntimeException('Incomplete status');
        $attachments=array_filter($post['media_attachments'] ?? [],static fn($a)=>
            in_array($a['type'] ?? '',['image','video','gifv','audio'],true) && !empty($a['url'] ?? $a['preview_url'] ?? ''));
        $media=social_status_media($attachments,$aid);
        if (count($media)!==count($attachments)) throw new RuntimeException('Incomplete Plus media');
        $next=['archive_id'=>$aid,'remote_id'=>$id,'uri'=>$post['uri'] ?? '','url'=>$url,
            'content_text'=>social_plain_text($post['content']),'spoiler_text'=>$post['spoiler_text'] ?? '',
            'visibility'=>$post['visibility'],'media_json'=>json_encode($media,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
            'published_at'=>$post['created_at'],'edited_at'=>$post['edited_at'] ?? '','author_id'=>$owner];
    }
    $full=$next;
    if ($next) {
        $next['native_hash']='';
        if (social_shared_owner($db,$aid,$owner)) {
            $body=social_body($db,$id);
            if ($body) $next=social_compact($next,$body);
            elseif ($next['visibility']!=='unlisted' || $reply) throw new RuntimeException('Missing shared post');
        }
    }
    if (!$next && !$old) return [0,0,false];
    if ($next && $old && !array_diff_assoc($next,$old)) return [0,0,false];
    $hasImage=static fn($s)=>$s && in_array('image',array_column(json_decode($s['media_json'],true,512,JSON_THROW_ON_ERROR),'type'),true);
    $gallery=$hasImage($old) || $hasImage($next);
    $candidates=$gallery && $next && personal_photo_gallery_job_enabled()
        ? personal_photo_gallery_prepare_social_candidates($full,$archive) : [];
    $affected=[];
    plus_begin_immediate($db);
    try {
        if (!$row('SELECT 1 FROM plus_social_archives WHERE id=? AND account_id=? AND frozen_at IS NULL',[$aid,$owner])) {
            throw new RuntimeException('Inactive social archive');
        }
        if ($next) {
            $db->prepare('INSERT INTO plus_social_statuses
                (archive_id,remote_id,uri,url,content_text,spoiler_text,visibility,media_json,published_at,edited_at,author_id,native_hash,updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(archive_id,remote_id) DO UPDATE SET
                uri=excluded.uri,url=excluded.url,content_text=excluded.content_text,spoiler_text=excluded.spoiler_text,
                visibility=excluded.visibility,media_json=excluded.media_json,published_at=excluded.published_at,
                edited_at=excluded.edited_at,author_id=excluded.author_id,native_hash=excluded.native_hash,updated_at=excluded.updated_at')
                ->execute([...array_values($next),time()]);
        } else $db->prepare('DELETE FROM plus_social_statuses WHERE archive_id=? AND remote_id=?')->execute($args);
        if ($gallery) {
            $del=$db->prepare("DELETE FROM plus_photo_gallery_occurrences WHERE source_type='social' AND source_id=? RETURNING asset_key");
            $del->execute(["$aid:$id"]);
            $affected=array_fill_keys($del->fetchAll(PDO::FETCH_COLUMN),true);
            foreach ($candidates as $key=>$c) {
                personal_photo_gallery_merge_assets($db,$key,$c['merge_asset_keys']);
                $db->prepare('INSERT OR IGNORE INTO plus_photo_gallery_assets(asset_key) VALUES(?)')->execute([$key]);
                $db->prepare('INSERT INTO plus_photo_gallery_occurrences
                    (source_type,source_id,source_url,asset_key,media_id,position,alt_text,caption,source_title,published_at,context_text)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute(['social',$c['source_id'],$c['source_url'],$key,$c['media_id'],
                        $c['position'],$c['alt'],'',$c['source_title'],$c['published_at'],$c['context']]);
                $affected[$key]=true;
            }
            $keys=[];
            foreach ($affected as $key=>$_) {
                if ($row('SELECT 1 FROM plus_photo_gallery_occurrences WHERE asset_key=?',[$key])) $keys[]=$key;
                else $db->prepare('DELETE FROM plus_photo_gallery_assets WHERE asset_key=? AND NOT EXISTS (SELECT 1 FROM plus_photo_gallery_overrides v WHERE v.asset_key=plus_photo_gallery_assets.asset_key)')->execute([$key]);
            }
            if ($keys) personal_photo_gallery_schedule_classifications($keys);
        }
        $db->exec('COMMIT');
    } catch (\Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    return [1,count($affected),$old && $old['media_json']!=='[]' && $old['media_json']!==($next['media_json'] ?? '')];
}

function social_apply_events(array $batch): array {
    if (PHP_SAPI!=='cli' || getenv('PUREBLOG_SOCIAL_EVENT_MODE')!=='1' || !is_array($batch['posts'] ?? null)) {
        throw new RuntimeException('Expected CLI social event batch');
    }
    $lock=fopen(PUREBLOG_PLUS_DATA_PATH.'/social-sync.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Plus sync busy');
    try {
        $connection=social_connection();
        if (!social_connected($connection)) throw new RuntimeException('Missing Plus connection');
        $aid=social_active_archive_id($connection);
        $db=plus_database();
        $q=$db->prepare('SELECT * FROM plus_social_archives WHERE id=?');
        $q->execute([$aid]);
        $archive=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (!$archive || social_light_origin()==='' || $archive['instance_url']!==social_light_origin() ||
            $connection['instance_url']!==social_light_origin() || $archive['account_id']!==$batch['account'] || $connection['account_id']!==$batch['account']) {
            throw new RuntimeException('Plus account mismatch');
        }
        $updated=$assets=0;
        $prune=false;
        try {
            foreach ($batch['posts'] as $id=>$p) {
                [$n,$a,$removed]=social_apply_status($db,$archive,(string)$id,$p,$batch['approved'][$id] ?? false);
                $updated+=$n;
                $assets+=$a;
                $prune=$prune || $removed;
            }
        } finally {
            // Earlier rows commit independently. A retry will skip their changes.
            if ($prune) social_prune_unreferenced_media($aid);
        }
        $db->prepare("UPDATE plus_social_connection SET last_sync_at=?,last_error='',updated_at=? WHERE id=1 AND active_archive_id=?")
            ->execute([time(),time(),$aid]);
        return compact('updated','assets');
    } finally {
        fclose($lock);
        cache_clear();
    }
}
