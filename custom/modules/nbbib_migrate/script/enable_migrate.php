<?php

/**
 * @file
 * Enables nbbib_migrate and every module it depends on.
 *
 * The migration modules are not in core.extension, so each deploy's extension
 * sync uninstalls them; run this before running or rolling back migrations.
 * Enabling only makes the migrations available (drush ms); it runs none.
 *
 * The packages (migrate_plus, migrate_tools, migrate_source_csv) are part of
 * the build via composer.json, so no composer step is needed here.
 *
 * Usage:
 *   drush scr modules/custom/nbbib_migrate/script/enable_migrate.php
 */

$module = 'nbbib_migrate';

$module_list = \Drupal::service('extension.list.module');
$module_handler = \Drupal::moduleHandler();
$available = $module_list->reset()->getList();

if (!isset($available[$module])) {
  echo "[ERROR] $module is not in the codebase.\n";
  return;
}

// requires: the full dependency tree, not just direct dependencies.
$needed = array_merge(array_keys($available[$module]->requires), [$module]);

$missing = array_diff($needed, array_keys($available));
if ($missing) {
  echo "[ERROR] Missing from the codebase: " . implode(', ', $missing) . "\n";
  echo "Add them to build/composer.json and deploy; nothing was enabled.\n";
  return;
}

$to_enable = array_values(array_filter($needed, fn($name) => !$module_handler->moduleExists($name)));

if (!$to_enable) {
  echo "$module and all its dependencies are already enabled.\n";
  return;
}

\Drupal::service('module_installer')->install([$module], TRUE);
echo "Enabled: " . implode(', ', $to_enable) . "\n";
echo "Migrations are available (drush ms); none were run.\n";
