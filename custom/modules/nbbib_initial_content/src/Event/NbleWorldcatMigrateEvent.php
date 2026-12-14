<?php

namespace Drupal\nbbib_initial_content\Event;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\migrate\Event\MigrateEvents;
use Drupal\migrate\Event\MigrateImportEvent;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate_plus\Event\MigrateEvents as MigratePlusEvents;
use Drupal\migrate_plus\Event\MigratePrepareRowEvent;
use Drupal\nbbib_initial_content\NbBibMigrationTrait;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * NBLE WorldCat migrations: skip duplicates, link NBLE contributors.
 *
 * References and contributor paragraphs are created by the regular Zotero
 * migration subscribers. This subscriber only:
 * - skips rows whose normalized title + year already existed in NBBIB before
 *   the run (duplicates within the CSV were merged when it was built);
 * - rewrites names of NBLE people to the zotero_name of the contributor
 *   matched by NBLE URL, so existing contributors get linked.
 */
class NbleWorldcatMigrateEvent implements EventSubscriberInterface {

  use NbBibMigrationTrait;

  const MIGRATION_PREFIX = 'nbbib_18_nble_worldcat_';

  // CSV columns that can hold contributor names.
  const NAME_FIELDS = [
    'author',
    'editor',
    'series_editor',
    'translator',
    'contributor',
    'book_author',
  ];

  /**
   * Dependency injection for entity_type.manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $typeManager;

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * Normalized "title|year" keys of references that existed before the run.
   *
   * @var array|null
   */
  protected $index = NULL;

  /**
   * NBLE contributor lookups, keyed by NBLE URL.
   *
   * @var array
   */
  protected $contributors = [];

  /**
   * NBLE URLs keyed by NBLE name, read from the CSV.
   *
   * @var array|null
   */
  protected $nbleUrls = NULL;

  /**
   * Messages to print after each migration.
   *
   * @var string[]
   */
  protected $report = [];

  /**
   * Constructs a new NbleWorldcatMigrateEvent object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $type_manager
   *   Dependency injection for entity_type.manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   */
  public function __construct(EntityTypeManagerInterface $type_manager, Connection $database) {
    $this->typeManager = $type_manager;
    $this->database = $database;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents() {
    $events[MigratePlusEvents::PREPARE_ROW][] = ['onPrepareRow', 0];
    $events[MigrateEvents::POST_IMPORT][] = ['onPostImport', 0];
    return $events;
  }

  /**
   * Skip duplicates and point NBLE people at their existing contributors.
   *
   * @param \Drupal\migrate_plus\Event\MigratePrepareRowEvent $event
   *   The prepare-row event.
   */
  public function onPrepareRow(MigratePrepareRowEvent $event) {
    $migration = $event->getMigration();
    if (!str_starts_with($migration->id(), self::MIGRATION_PREFIX)) {
      return;
    }

    // Rows of other item types are skipped by this migration's process.
    $row = $event->getRow();
    $type = $migration->getProcess()['type'][0]['value'] ?? NULL;
    if ($row->getSourceProperty('item_type') != $type) {
      return;
    }

    // Duplicates: same normalized title and year as an existing reference.
    // Rows this migration already imported are not checked (they would match
    // their own reference, and skipping them would overwrite their map entry).
    if (empty($row->getIdMap()['destid1'])) {
      $title = $row->getSourceProperty('title');
      $year = substr(trim($row->getSourceProperty('publication_date')), 0, 4);
      $key = $this->key($title, $year);
      $this->buildIndex();

      if (isset($this->index[$key])) {
        $message = "Duplicate (title + year already in NBBIB): " . $row->getSourceProperty('key') . " \"$title\" ($year)";
        $this->report[] = $message;
        throw new MigrateSkipRowException($message, TRUE);
      }
    }

    // NBLE people: use the zotero_name of the contributor with their NBLE URL.
    $this->loadNbleUrls($migration->getSourceConfiguration()['path']);

    foreach (self::NAME_FIELDS as $field) {
      $names = array_filter(array_map('trim', explode(';', $row->getSourceProperty($field) ?? '')));
      foreach ($names as &$name) {
        if (isset($this->nbleUrls[$name])) {
          $name = $this->contributorName($this->nbleUrls[$name], $name) ?: $name;
        }
      }
      $row->setSourceProperty($field, implode(';', $names));
    }
  }

  /**
   * Print what was skipped or needs attention.
   *
   * @param \Drupal\migrate\Event\MigrateImportEvent $event
   *   The post-import event.
   */
  public function onPostImport(MigrateImportEvent $event) {
    if (!str_starts_with($event->getMigration()->id(), self::MIGRATION_PREFIX)) {
      return;
    }

    echo "\n" . $event->getMigration()->id() . ": " . count($this->report) . " notices.\n";
    foreach ($this->report as $line) {
      echo "  - $line\n";
    }
    $this->report = [];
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
  protected function contributorName($url, $nble_name) {
    if (array_key_exists($url, $this->contributors)) {
      return $this->contributors[$url];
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
    elseif (empty($storage->getQuery()->condition('zotero_name', $nble_name)->accessCheck(FALSE)->execute())) {
      $this->report[] = "No contributor for $url; a new contributor \"$nble_name\" will be created if the subject is credited";
    }

    return $this->contributors[$url] = $name;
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
      $this->nbleUrls[trim($line[$name_col])] = trim($line[$url_col]);
    }
    fclose($handle);
  }

  /**
   * Load normalized title + year keys of all existing references once.
   */
  protected function buildIndex() {
    if ($this->index !== NULL) {
      return;
    }

    $this->index = [];
    foreach (array_unique(self::getZoteroTypeMappings()) as $table) {
      $result = $this->database->select($table, 'r')
        ->fields('r', ['title', 'publication_year'])
        ->execute();

      foreach ($result as $record) {
        $this->index[$this->key($record->title ?? '', (string) ($record->publication_year ?? ''))] = TRUE;
      }
    }
  }

  /**
   * Build a normalized "title|year" key.
   *
   * @param string $title
   *   The title.
   * @param string $year
   *   The publication year.
   *
   * @return string
   *   Lowercase title without punctuation and spaces, followed by the year.
   */
  protected function key($title, $year) {
    $title = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($title));
    return "$title|" . trim($year);
  }

}
