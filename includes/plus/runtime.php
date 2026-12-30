<?php

declare(strict_types=1);

require_once __DIR__ . '/capabilities.php';
require_once __DIR__ . '/migrations.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/job-runner.php';
require_once __DIR__ . '/media-settings.php';
require_once __DIR__ . '/local-media.php';
require_once __DIR__ . '/s3-media.php';
require_once __DIR__ . '/openai-alt-text.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/photo-gallery.php';
require_once __DIR__ . '/indieauth.php';
require_once __DIR__ . '/micropub.php';
require_once __DIR__ . '/webmentions.php';
require_once __DIR__ . '/webmention-sender.php';
require_once __DIR__ . '/social-connector.php';

plus_register_capability('plus.runtime', 1, 0);
