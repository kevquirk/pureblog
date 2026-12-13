<?php

declare(strict_types=1);

if (!function_exists('font_stack_css') || !function_exists('require_setup_redirect')) {
    header('Location: ' . (function_exists('base_path') ? base_path() : '') . '/');
    exit;
}

$post = $post ?? null;
$config = $config ?? [];
$fontStack = $fontStack ?? font_stack_css($config['theme']['font_stack'] ?? 'sans');
$pageTitle = $pageTitle ?? ($post['title'] ?? t('frontend.post_not_found'));
$metaDescription = $metaDescription ?? (!empty($post['description']) ? $post['description'] : '');
if (!empty($_COOKIE[session_name()]) || !empty($_COOKIE[get_remember_me_cookie_name()])) {
    start_admin_session();
    maybe_restore_admin_from_cookie();
}
$isAdminLoggedIn = is_admin_logged_in();

?>
<?php if ($__p = find_include('header')) require $__p; ?>
<?php render_masthead_layout($config, ['post' => $post ?? null]); ?>
    <main>
        <?php if (!$post): ?>
            <h2><?= e(t('frontend.post_not_found')) ?></h2>
            <p><?= e(t('frontend.post_not_found_detail')) ?></p>
        <?php else: ?>
            <?php
            $adjacentPosts = get_adjacent_posts_by_slug((string) ($post['slug'] ?? ''), false);
            $layoutName = preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string) ($post['layout'] ?? ''))) ?? '';
            $layoutFile = PUREBLOG_BASE_PATH . '/content/layouts/' . $layoutName . '.php';
            ?>
            <?php if ($layoutName !== '' && is_file($layoutFile)): ?>
                <?php render_layout_file($layoutFile, $post, $config, $adjacentPosts); ?>
            <?php else: ?>
            <article>
                <h1><?= e($post['title']) ?></h1>
                <?php if ($post['date'] || !empty($config['show_reading_time'])): ?>
                    <p class="post-date">
                        <?php if ($post['date']): ?>
                            <svg class="icon" aria-hidden="true"><use href="#icon-calendar"></use></svg> <time datetime="<?= e(format_datetime_for_display((string) $post['date'], $config, 'c')) ?>"><?= e(format_post_date_for_display((string) $post['date'], $config)) ?></time>
                        <?php endif; ?>
                        <?php if (!empty($config['show_reading_time'])): ?>
                            <?php if ($post['date']): ?> &nbsp;|&nbsp; <?php endif; ?><svg class="icon" aria-hidden="true"><use href="#icon-clock"></use></svg> <?= e(calculate_reading_time((string) ($post['content'] ?? ''))) ?>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>

                <?= render_markdown($post['content'], ['post_title' => (string) ($post['title'] ?? '')]) ?>
                <?= render_layout_partial('post-meta', [
                    'post' => $post,
                    'config' => $config,
                    'post_title' => (string) ($post['title'] ?? ''),
                    'content_title' => (string) ($post['title'] ?? ''),
                    'previous_post' => $adjacentPosts['previous'] ?? null,
                    'next_post' => $adjacentPosts['next'] ?? null,
                ]) ?>
            </article>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($isAdminLoggedIn): ?>
            <a class="admin-edit-link" href="<?= e(base_path() . '/admin/edit-post.php?slug=' . urlencode((string) ($post['slug'] ?? ''))) ?>">
                <svg class="icon" aria-hidden="true"><use href="#icon-edit"></use></svg>
                <span><?= e(t('frontend.edit_post')) ?></span>
            </a>
        <?php endif; ?>
    </main>
    <?php render_footer_layout($config, ['post' => $post ?? null]); ?>
</body>
</html>
