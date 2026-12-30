<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$config = load_config();
$fontStack = font_stack_css($config['theme']['admin_font_stack'] ?? 'sans');

$errors = [];
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['admin_action_id'])) {
    verify_csrf();
    $fontChoice = $_POST['font_stack'] ?? 'sans';
    $adminFontChoice = $_POST['admin_font_stack'] ?? 'sans';
    $adminColorMode = $_POST['admin_color_mode'] ?? 'auto';
    $colorMode = $_POST['color_mode'] ?? 'light';

    if (!in_array($fontChoice, ['sans', 'serif', 'mono'], true)) {
        $errors[] = t('admin.settings.theme.error_font');
    }

    if (!in_array($adminFontChoice, ['sans', 'serif', 'mono'], true)) {
        $errors[] = t('admin.settings.theme.error_admin_font');
    }

    if (!in_array($adminColorMode, ['light', 'dark', 'auto'], true)) {
        $errors[] = t('admin.settings.theme.error_admin_color');
    }

    if (!in_array($colorMode, ['light', 'dark', 'auto'], true)) {
        $errors[] = t('admin.settings.theme.error_color_mode');
    }

    if (!$errors) {
        $config['theme']['font_stack'] = $fontChoice;
        $config['theme']['admin_font_stack'] = $adminFontChoice;
        $config['theme']['admin_color_mode'] = $adminColorMode;
        $config['theme']['color_mode'] = $colorMode;

        if (save_config($config)) {
            $notice = t('admin.settings.theme.notice_updated');
        } else {
            $errors[] = t('admin.settings.theme.error_save');
        }
    }
}

$adminTitle = t('admin.settings.theme.page_title');
require __DIR__ . '/../includes/admin-head.php';
?>
    <main class="mid">
        <h1><?= e(t('admin.settings.theme.heading')) ?></h1>
        <?php require __DIR__ . '/../includes/admin-settings-nav.php'; ?>
        <?php require __DIR__ . '/../includes/admin-notices.php'; ?>

        <nav class="admin-actions">
            <button class="save" type="submit" form="settings-form" aria-label="<?= e(t('admin.settings.nav.save')) ?>">
                <svg class="icon" aria-hidden="true"><use href="#icon-save"></use></svg>
                <?= e(t('admin.settings.nav.save')) ?>
            </button>
        </nav>

        <form method="post" id="settings-form">
            <?= csrf_field() ?>

            <section class="section-divider">
                <span class="title"><?= e(t('admin.settings.theme.section_fonts')) ?></span>

                <label><b><?= e(t('admin.settings.theme.site_font')) ?></b></label>
                <label class="inline-radio font-preview font-preview-sans" for="font_stack_sans">
                    <input type="radio" id="font_stack_sans" name="font_stack" value="sans" <?= ($config['theme']['font_stack'] ?? 'sans') === 'sans' ? 'checked' : '' ?>>
                    Sans (Inter)
                </label>
                <label class="inline-radio font-preview font-preview-serif" for="font_stack_serif">
                    <input type="radio" id="font_stack_serif" name="font_stack" value="serif" <?= ($config['theme']['font_stack'] ?? 'sans') === 'serif' ? 'checked' : '' ?>>
                    Serif (Merriweather)
                </label>
                <label class="inline-radio font-preview font-preview-mono" for="font_stack_mono">
                    <input type="radio" id="font_stack_mono" name="font_stack" value="mono" <?= ($config['theme']['font_stack'] ?? 'sans') === 'mono' ? 'checked' : '' ?>>
                    Mono (Iosevka)
                </label>

                <label><b><?= e(t('admin.settings.theme.admin_font')) ?></b></label>
                <label class="inline-radio font-preview font-preview-sans" for="admin_font_stack_sans">
                    <input type="radio" id="admin_font_stack_sans" name="admin_font_stack" value="sans" <?= ($config['theme']['admin_font_stack'] ?? 'sans') === 'sans' ? 'checked' : '' ?>>
                    Sans (Inter)
                </label>
                <label class="inline-radio font-preview font-preview-serif" for="admin_font_stack_serif">
                    <input type="radio" id="admin_font_stack_serif" name="admin_font_stack" value="serif" <?= ($config['theme']['admin_font_stack'] ?? 'sans') === 'serif' ? 'checked' : '' ?>>
                    Serif (Merriweather)
                </label>
                <label class="inline-radio font-preview font-preview-mono" for="admin_font_stack_mono">
                    <input type="radio" id="admin_font_stack_mono" name="admin_font_stack" value="mono" <?= ($config['theme']['admin_font_stack'] ?? 'sans') === 'mono' ? 'checked' : '' ?>>
                    Mono (Iosevka)
                </label>
            </section>

            <section class="section-divider">
                <span class="title"><?= e(t('admin.settings.theme.section_color_mode')) ?></span>

                <label><b><?= e(t('admin.settings.theme.site_color_mode')) ?></b></label>
                <label class="inline-radio" for="color_mode_light">
                    <input type="radio" id="color_mode_light" name="color_mode" value="light" <?= ($config['theme']['color_mode'] ?? 'light') === 'light' ? 'checked' : '' ?>>
                    <?= e(t('admin.settings.theme.color_light')) ?>
                </label>
                <label class="inline-radio" for="color_mode_dark">
                    <input type="radio" id="color_mode_dark" name="color_mode" value="dark" <?= ($config['theme']['color_mode'] ?? 'light') === 'dark' ? 'checked' : '' ?>>
                    <?= e(t('admin.settings.theme.color_dark')) ?>
                </label>
                <label class="inline-radio" for="color_mode_auto">
                    <input type="radio" id="color_mode_auto" name="color_mode" value="auto" <?= ($config['theme']['color_mode'] ?? 'light') === 'auto' ? 'checked' : '' ?>>
                    <?= e(t('admin.settings.theme.color_auto')) ?>
                </label>

                <label><b><?= e(t('admin.settings.theme.admin_color_mode')) ?></b></label>
                <label class="inline-radio" for="admin_color_mode_light">
                    <input type="radio" id="admin_color_mode_light" name="admin_color_mode" value="light" <?= ($config['theme']['admin_color_mode'] ?? 'auto') === 'light' ? 'checked' : '' ?>>
                    <?= e(t('admin.settings.theme.color_light')) ?>
                </label>
                <label class="inline-radio" for="admin_color_mode_dark">
                    <input type="radio" id="admin_color_mode_dark" name="admin_color_mode" value="dark" <?= ($config['theme']['admin_color_mode'] ?? 'auto') === 'dark' ? 'checked' : '' ?>>
                    <?= e(t('admin.settings.theme.color_dark')) ?>
                </label>
                <label class="inline-radio" for="admin_color_mode_auto">
                    <input type="radio" id="admin_color_mode_auto" name="admin_color_mode" value="auto" <?= ($config['theme']['admin_color_mode'] ?? 'auto') === 'auto' ? 'checked' : '' ?>>
                    <?= e(t('admin.settings.theme.color_auto')) ?>
                </label>
            </section>

        </form>
    </main>
<?php require __DIR__ . '/../includes/admin-footer.php'; ?>
