<?php

namespace Drupal\nbbib_migrate\Event;

use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate\Row;

/**
 * NBLE primary sources migrations.
 *
 * Adds to the shared duplicate check: NBLE people are linked to the
 * contributor with their NBLE URL, and rows from NBLE get a provenance note.
 */
class NblePrimaryMigrateEvent extends DuplicateCheckMigrateEvent {

  const MIGRATION_PREFIX = 'nbbib_18_nble_primary_';

  // Between "NB Authors' Archival Papers" (30) and "New Brunswick Imprints"
  // (40).
  const MENU_WEIGHT = 35;

  const NBLE_NOTE = 'Reference retrieved from New Brunswick Literary Encyclopedia using Claude AI';

  /**
   * Contributor zotero_names keyed by NBLE URL.
   *
   * @var array
   */
  protected $nbleContributors = [];

  /**
   * NBLE URLs keyed by NBLE name, read from the CSV.
   *
   * @var array|null
   */
  protected $nbleUrls = NULL;

  /**
   * NBLE people: use the zotero_name of the contributor with their NBLE URL.
   *
   * {@inheritdoc}
   */
  protected function contributorName($name, MigrationInterface $migration) {
    $this->loadNbleUrls($migration->getSourceConfiguration()['path']);
    if (isset($this->nbleUrls[$name])) {
      return $this->nbleContributorName($this->nbleUrls[$name], $name) ?: $name;
    }
    return $name;
  }

  /**
   * {@inheritdoc}
   */
  protected function provenanceNotes(Row $row) {
    return trim($row->getSourceProperty('nble_url') ?? '') !== '' ? [self::NBLE_NOTE] : [];
  }

  /**
   * Get the zotero_name to use for an NBLE subject.
   *
   * @param string $url
   *   The NBLE URL of the subject.
   * @param string $nble_name
   *   The subject's name as listed in NBLE.
   *
   * @return string|null
   *   The zotero_name of the contributor matched by URL, or NULL if there is
   *   no single match (the subject is then matched or created by name).
   */
  protected function nbleContributorName($url, $nble_name) {
    if (array_key_exists($url, $this->nbleContributors)) {
      return $this->nbleContributors[$url];
    }

    $storage = $this->typeManager->getStorage('yabrm_contributor');
    $http = preg_replace('/^https:/', 'http:', $url);
    $ids = $storage->getQuery()
      ->condition('nble_url.uri', [$url, "$url/", $http, "$http/"], 'IN')
      ->accessCheck(FALSE)
      ->execute();

    $name = NULL;

    if (count($ids) == 1) {
      $contributor = $storage->load(reset($ids));
      $name = trim($contributor->getZoteroName() ?? '');

      // Imports link contributors by zotero_name: set it if it is missing.
      if ($name === '') {
        $contributor->setZoteroName($nble_name);
        $contributor->save();
        $name = $nble_name;
        $this->report[] = "Set missing zotero_name \"$nble_name\" on contributor " . $contributor->id() . " ($url)";
      }
    }
    elseif (count($ids) > 1) {
      $this->report[] = "Several contributors have NBLE URL $url (IDs " . implode(', ', $ids) . "); linking by name \"$nble_name\"";
    }

    return $this->nbleContributors[$url] = $name;
  }

  /**
   * Read the NBLE name => URL pairs from the CSV once.
   *
   * @param string $path
   *   The CSV path.
   */
  protected function loadNbleUrls($path) {
    if ($this->nbleUrls !== NULL) {
      return;
    }

    $this->nbleUrls = [];
    $handle = fopen($path, 'r');
    $header = fgetcsv($handle);
    $url_col = array_search('NBLE URL', $header);
    $name_col = array_search('NBLE Name', $header);

    while (($line = fgetcsv($handle)) !== FALSE) {
      if (trim($line[$name_col]) !== '') {
        $this->nbleUrls[trim($line[$name_col])] = trim($line[$url_col]);
      }
    }
    fclose($handle);
  }

}
