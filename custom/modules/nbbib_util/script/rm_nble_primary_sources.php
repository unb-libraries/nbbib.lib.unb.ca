<?php

/**
 * @file
 * Undo nbbib_1001_nble_primary_sources: remove appended NBLE primary sources.
 *
 * Removes each CSV primary_sources HTML block from any contributor source
 * field containing it. Dry run by default; pass 'apply' to save changes:
 *   drush scr modules/custom/nbbib_util/script/rm_nble_primary_sources.php apply
 */

$dry_run = !(isset($extra[0]) && $extra[0] == 'apply');

$csv_path = DRUPAL_ROOT . '/' . \Drupal::service('extension.list.module')->getPath('nbbib_initial_content') . '/data/csv/nbbib_1001_nble_primary_sources.csv';
$handle = fopen($csv_path, 'r');
fgetcsv($handle);
$blocks = [];
while (($line = fgetcsv($handle)) !== FALSE) {
  // Same trim as the migration subscriber.
  $blocks[$line[0]] = trim($line[2]);
}
fclose($handle);

$storage = \Drupal::entityTypeManager()->getStorage('yabrm_contributor');
$ids = $storage->getQuery()
  ->condition('source.value', '', '<>')
  ->accessCheck(FALSE)
  ->execute();

$count = 0;
foreach ($storage->loadMultiple($ids) as $contributor) {
  $source = $contributor->get('source')->value;
  $new = $source;

  foreach ($blocks as $url => $html) {
    if (strpos($new, $html) !== FALSE) {
      // The migration joined with "\n"; remove that separator too.
      $new = str_replace(["\n$html", $html], '', $new);
      echo "Contributor [" . $contributor->id() . "] " . $contributor->getName() . ": removing primary sources from $url\n";
    }
  }

  if ($new !== $source) {
    $count++;
    if (!$dry_run) {
      $new = trim($new);
      $contributor->set('source', [
        'value' => $new === '' ? NULL : $new,
        'format' => $contributor->get('source')->format,
      ]);
      $contributor->save();
    }
  }
}

echo "\n" . ($dry_run ? "[DRY RUN] Would update" : "Updated") . " $count contributors.\n" . ($dry_run ? "Pass 'apply' to save changes.\n" : '');
