<?php

declare(strict_types=1);

// Form fields only. Keep the existing config keys so upgrades preserve credentials.
const PLUS_MEDIA_FIELDS = [
    'local-media' => [
        'name_key' => 'admin.settings.plugins.bundled.local_media.name',
        'description_key' => 'admin.settings.plugins.bundled.local_media.description',
        'settings' => [],
    ],
    's3-media' => [
        'name_key' => 'admin.settings.plugins.bundled.s3_media.name',
        'description_key' => 'admin.settings.plugins.bundled.s3_media.description',
        'settings' => [
            'endpoint' => ['type' => 'url', 'label' => 'S3 endpoint', 'label_key' => 'admin.settings.plugins.bundled.s3_media.endpoint', 'default' => ''],
            'region' => ['type' => 'text', 'label' => 'Region', 'label_key' => 'admin.settings.plugins.bundled.s3_media.region', 'default' => 'auto'],
            'bucket' => ['type' => 'text', 'label' => 'Bucket', 'label_key' => 'admin.settings.plugins.bundled.s3_media.bucket', 'default' => ''],
            'access_key' => ['type' => 'text', 'label' => 'Access key', 'label_key' => 'admin.settings.plugins.bundled.s3_media.access_key', 'default' => ''],
            'secret_key' => ['type' => 'password', 'label' => 'Secret key', 'label_key' => 'admin.settings.plugins.bundled.s3_media.secret_key', 'default' => ''],
            'public_base_url' => ['type' => 'url', 'label' => 'Public media URL', 'label_key' => 'admin.settings.plugins.bundled.s3_media.public_base_url', 'default' => ''],
        ],
    ],
    'openai-alt-text' => [
        'name_key' => 'admin.settings.plugins.bundled.openai_alt.name',
        'description_key' => 'admin.settings.plugins.bundled.openai_alt.description',
        'settings' => [
            'api_key' => ['type' => 'password', 'label' => 'API key', 'label_key' => 'admin.settings.plugins.bundled.openai_alt.api_key', 'default' => ''],
            'model' => ['type' => 'text', 'label' => 'Model', 'label_key' => 'admin.settings.plugins.bundled.openai_alt.model', 'default' => 'gpt-5.5'],
            'language' => ['type' => 'text', 'label' => 'Output language', 'label_key' => 'admin.settings.plugins.bundled.openai_alt.language', 'default' => 'English'],
        ],
    ],
    'personal-photo-gallery' => [
        'name_key' => 'admin.settings.plugins.bundled.photo_gallery.name',
        'description_key' => 'admin.settings.plugins.bundled.photo_gallery.description',
        'settings' => [
            'route' => [
                'type' => 'text', 'label' => 'Public path',
                'label_key' => 'admin.settings.plugins.bundled.photo_gallery.route', 'default' => 'gallery',
            ],
            'title' => [
                'type' => 'text', 'label' => 'Gallery title',
                'label_key' => 'admin.settings.plugins.bundled.photo_gallery.title', 'default' => '',
            ],
            'page_size' => [
                'type' => 'select', 'label' => 'Photos per page',
                'label_key' => 'admin.settings.plugins.bundled.photo_gallery.page_size', 'default' => '24',
                'options' => ['24' => '24', '36' => '36'],
            ],
            'positive_tags' => [
                'type' => 'text', 'label' => 'Personal-photo tags',
                'label_key' => 'admin.settings.plugins.bundled.photo_gallery.positive_tags', 'default' => '',
            ],
        ],
    ],
];

function plus_storage_id(?string $id = null, ?array $config = null): string
{
    $config ??= load_config();
    $id ??= (string) ($config['plugins']['providers']['media.storage'] ?? '');
    if ($id === '' || $id === 'local-media') return 'local-media';
    if ($id === 's3-media' && in_array($id, (array) ($config['plugins']['enabled'] ?? []), true)) return $id;
    throw new RuntimeException('Invalid or disabled media storage.');
}

function plus_openai_settings(string $purpose, ?array $config = null): array
{
    $config ??= load_config();
    if (($config['plugins']['providers'][$purpose] ?? '') !== 'openai-alt-text'
        || !in_array('openai-alt-text', (array) ($config['plugins']['enabled'] ?? []), true)) {
        throw new RuntimeException('Media assistance is not enabled.');
    }
    return plus_media_settings('openai-alt-text', $config);
}

function plus_media_label(array $plugin, string $field): string
{
    $key = trim((string) ($plugin[$field . '_key'] ?? ''));
    return $key !== '' ? t($key) : (string) ($plugin[$field] ?? '');
}

function plus_media_setting_label(array $definition, string $fallback): string
{
    $key = trim((string) ($definition['label_key'] ?? ''));
    return $key !== '' ? t($key) : (string) ($definition['label'] ?? $fallback);
}

function plus_media_settings(string $id, ?array $config = null): array
{
    $config ??= load_config();
    $plugin = PLUS_MEDIA_FIELDS[$id] ?? null;
    if ($plugin === null) {
        return [];
    }
    $saved = (array) ($config['plugins']['settings'][$id] ?? []);
    $result = [];
    foreach ($plugin['settings'] as $key => $definition) {
        $result[$key] = array_key_exists($key, $saved) ? $saved[$key] : ($definition['default'] ?? '');
    }
    return $result;
}

/**
 * @param array<string,mixed> $currentConfig
 * @param array<string,mixed> $input
 * @return array{plugins:array<string,mixed>,errors:list<array<string,string>>}
 */
function plus_prepare_media_configuration(array $currentConfig, array $input): array
{
    $plugins = PLUS_MEDIA_FIELDS;
    $requestedEnabled = array_values(array_filter((array) ($input['enabled'] ?? []), 'is_string'));
    $storageProvider = trim((string) ($input['provider']['media.storage'] ?? 'local-media'));
    $altProvider = trim((string) ($input['provider']['media.alt_suggestion'] ?? ''));
    $photoProvider = trim((string) ($input['provider']['media.photo_classification'] ?? ''));
    $requestedEnabled[] = 'local-media';
    if ($storageProvider !== '') $requestedEnabled[] = $storageProvider;
    if ($altProvider !== '') $requestedEnabled[] = $altProvider;
    if ($photoProvider !== '') $requestedEnabled[] = $photoProvider;
    $enabled = array_values(array_unique(array_intersect($requestedEnabled, array_keys($plugins))));
    $errors = [];
    foreach (['media.storage' => $storageProvider, 'media.alt_suggestion' => $altProvider, 'media.photo_classification' => $photoProvider] as $capability => $providerId) {
        if ($providerId === '' && $capability !== 'media.storage') continue;
        $allowed = $capability === 'media.storage' ? ['local-media', 's3-media'] : ['openai-alt-text'];
        if (!in_array($providerId, $allowed, true)) {
            $errors[] = ['code' => 'provider', 'field' => $capability, 'plugin' => $providerId];
        }
    }

    $settings = (array) ($currentConfig['plugins']['settings'] ?? []);
    foreach ($plugins as $id => $plugin) {
        $submitted = (array) ($input['settings'][$id] ?? []);
        $current = (array) ($settings[$id] ?? []);
        foreach ($plugin['settings'] as $key => $definition) {
            $type = (string) $definition['type'];
            $value = $type === 'checkbox' ? !empty($submitted[$key]) : trim((string) ($submitted[$key] ?? ''));
            if ($type === 'password' && $value === '' && isset($current[$key])) $value = $current[$key];
            if ($value === '' && array_key_exists('default', $definition) && $type !== 'password') {
                $value = $definition['default'];
            }
            if ($type === 'select' && !array_key_exists((string) $value, (array) ($definition['options'] ?? []))) {
                $value = (string) ($definition['default'] ?? array_key_first((array) $definition['options']));
            }
            $isSelected = $id === $storageProvider || $id === $altProvider || $id === $photoProvider;
            if ($isSelected && $value === '') {
                $errors[] = ['code' => 'required', 'field' => plus_media_setting_label($definition, $key), 'plugin' => plus_media_label($plugin, 'name')];
            }
            if ($value !== '' && $type === 'url'
                && (!filter_var($value, FILTER_VALIDATE_URL) || parse_url($value, PHP_URL_SCHEME) !== 'https')) {
                $errors[] = ['code' => 'url', 'field' => plus_media_setting_label($definition, $key), 'plugin' => plus_media_label($plugin, 'name')];
            }
            $settings[$id][$key] = $value;
        }
    }
    return [
        'plugins' => [
            'enabled' => $enabled,
            'providers' => [
                'media.storage' => $storageProvider,
                'media.alt_suggestion' => $altProvider,
                'media.photo_classification' => $photoProvider,
            ],
            'settings' => $settings,
        ],
        'errors' => $errors,
    ];
}
