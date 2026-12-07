<?php

/**
 * @file
 * Include global settings overrides here.
 */

// Redis.
$settings['cache_prefix']['default'] = 'DRUPAL_SITE_ID_';
$conf['chq_redis_cache_enabled'] = TRUE;
require_once dirname(__FILE__) . "/settings.redis.inc";

// Newrelic.
if (extension_loaded('newrelic')) {
  require_once dirname(__FILE__) . "/settings.newrelic.inc";
}

$settings['config_sync_directory'] = 'DRUPAL_CONFIGURATION_DIR';

// Google Books API key for the cover import (NBBIB-638). Without it the
// cover import skips Google Books and uses Open Library alone.
$settings['nbbib_cover_import_google_books_key'] = getenv('GOOGLE_BOOKS_API_KEY') ?: '';
