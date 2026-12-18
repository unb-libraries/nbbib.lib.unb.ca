<?php

namespace Drupal\nbbib_migrate\Event;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\migrate\Event\MigrateEvents;
use Drupal\migrate\Event\MigrateImportEvent;
use Drupal\migrate\Event\MigratePostRowSaveEvent;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate_plus\Event\MigrateEvents as MigratePlusEvents;
use Drupal\migrate_plus\Event\MigratePrepareRowEvent;
use Drupal\nbbib_migrate\NbBibMigrationTrait;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * NBLE primary sources migrations: duplicate checks and migration notes.
 *
 * References and contributor paragraphs are created by the regular Zotero
 * migration subscribers. This one:
 * - links NBLE people to the contributor matched by NBLE URL;
 * - skips rows identical (title, contributors, year) to an existing reference;
 * - writes notes_migration with possible duplicates (references or
 *   contributors), or "100%" when there are none, and NBLE provenance;
 * - marks rows with no possible duplicates to be published on import.
 */
class NblePrimaryMigrateEvent implements EventSubscriberInterface {

  use NbBibMigrationTrait;

  const MIGRATION_PREFIX = 'nbbib_18_nble_primary_';

  // CSV columns that can hold contributor names.
  const NAME_FIELDS = [
    'author',
    'editor',
    'series_editor',
    'translator',
    'contributor',
    'book_author',
  ];

  // Minimum title similarity for a reference to be considered at all.
  const TITLE_MIN = 0.85;

  // Minimum confidence to flag a possible duplicate.
  const FLAG_MIN = 0.8;

  const NBLE_NOTE = 'Reference retrieved from New Brunswick Literary Encyclopedia using Claude AI';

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
   * The transliteration service.
   *
   * @var \Drupal\Component\Transliteration\TransliterationInterface
   */
  protected $transliteration;

  /**
   * References that existed before the run, keyed by publication year.
   *
   * @var array|null
   */
  protected $references = NULL;

  /**
   * Contributors that existed before the run.
   *
   * 'exact' holds zotero_names; 'bucket' groups [id, name, last, first] by
   * the first letter of the normalized last name.
   *
   * @var array|null
   */
  protected $contributors = NULL;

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
   * Contributor notices to print after each migration.
   *
   * @var string[]
   */
  protected $report = [];

  /**
   * Skipped and flagged rows, one entry per match, for the details CSV.
   *
   * @var array[]
   */
  protected $details = [];

  /**
   * Row totals for the summary printed after each migration.
   *
   * @var int[]
   */
  protected $counts = ['skipped' => 0, 'unpublished' => 0, 'published' => 0];

  /**
   * Constructs a new NblePrimaryMigrateEvent object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $type_manager
   *   Dependency injection for entity_type.manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Component\Transliteration\TransliterationInterface $transliteration
   *   The transliteration service.
   */
  public function __construct(EntityTypeManagerInterface $type_manager, Connection $database, TransliterationInterface $transliteration) {
    $this->typeManager = $type_manager;
    $this->database = $database;
    $this->transliteration = $transliteration;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents() {
    $events[MigratePlusEvents::PREPARE_ROW][] = ['onPrepareRow', 0];
    $events[MigrateEvents::POST_ROW_SAVE][] = ['onPostRowSave', 0];
    $events[MigrateEvents::POST_IMPORT][] = ['onPostImport', 0];
    return $events;
  }

  /**
   * Link NBLE people, skip identical rows, note possible duplicates.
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

    // NBLE people: use the zotero_name of the contributor with their NBLE URL.
    $this->loadNbleUrls($migration->getSourceConfiguration()['path']);
    $names = [];

    foreach (self::NAME_FIELDS as $field) {
      $field_names = array_filter(array_map('trim', explode(';', $row->getSourceProperty($field) ?? '')));
      foreach ($field_names as &$name) {
        if (isset($this->nbleUrls[$name])) {
          $name = $this->nbleContributorName($this->nbleUrls[$name], $name) ?: $name;
        }
      }
      $row->setSourceProperty($field, implode(';', $field_names));
      $names = array_merge($names, $field_names);
    }

    // A re-imported row must not match its own reference.
    $self = NULL;
    if ($id = $row->getIdMap()['destid1'] ?? NULL) {
      $self = substr($migration->getDestinationConfiguration()['plugin'], strlen('entity:')) . ":$id";
    }

    $key = $row->getSourceProperty('key');
    $title = $row->getSourceProperty('title');
    $year = substr(trim($row->getSourceProperty('publication_date') ?? ''), 0, 4);
    $notes = [];
    $matches = [];

    if ($match = $this->findReference($title, $year, $names, $self)) {
      if ($match['identical'] && !$self) {
        $this->addDetail($key, 'skipped', $title, $year, 'reference', '', $match);
        $this->counts['skipped']++;
        throw new MigrateSkipRowException('', TRUE);
      }
      $notes[] = $this->note($match['confidence'], 'Possible duplicate of', $match);
      $matches[] = ['reference', '', $match];
    }

    foreach (array_unique($names) as $name) {
      if ($match = $this->findContributor($name)) {
        $notes[] = $this->note($match['confidence'], 'Contributor ' . Html::escape($name) . ' possibly duplicates', $match);
        $matches[] = ['contributor', $name, $match];
      }
    }

    // Clean new records are published (see ReferenceMigrateParagraphEvent).
    $row->setSourceProperty('publish_on_import', !$notes);
    if ($notes) {
      foreach ($matches as [$kind, $name, $match]) {
        $this->addDetail($key, 'unpublished', $title, $year, $kind, $name, $match);
      }
    }
    else {
      $notes[] = '100%: No possible duplicates found';
    }
    if (trim($row->getSourceProperty('nble_url') ?? '') !== '') {
      $notes[] = self::NBLE_NOTE;
    }

    $row->setSourceProperty('notes_migration', $notes ? '<p>' . implode("</p>\n<p>", $notes) . '</p>' : NULL);
  }

  /**
   * Count saved rows as published or unpublished.
   *
   * @param \Drupal\migrate\Event\MigratePostRowSaveEvent $event
   *   The post-row-save event.
   */
  public function onPostRowSave(MigratePostRowSaveEvent $event) {
    if (!str_starts_with($event->getMigration()->id(), self::MIGRATION_PREFIX)) {
      return;
    }
    $published = (bool) $event->getRow()->getSourceProperty('publish_on_import');
    $this->counts[$published ? 'published' : 'unpublished']++;
  }

  /**
   * Record a skipped or flagged row's match for the details CSV.
   *
   * @param string $key
   *   The row key.
   * @param string $outcome
   *   'skipped' or 'unpublished'.
   * @param string $title
   *   The row title.
   * @param string $year
   *   The row publication year.
   * @param string $kind
   *   'reference' or 'contributor'.
   * @param string $name
   *   The row's contributor name, for contributor matches.
   * @param array $match
   *   The match from findReference() or findContributor().
   */
  protected function addDetail($key, $outcome, $title, $year, $kind, $name, array $match) {
    $this->details[] = [
      $key,
      $outcome,
      $title,
      $year,
      $kind,
      $name,
      round($match['confidence'] * 100),
      $match['type'],
      $match['id'],
      $match['label'],
    ];
  }

  /**
   * Write the details CSV to the temporary directory.
   *
   * @param string $migration_id
   *   The migration ID, used in the file name.
   *
   * @return string|null
   *   The file path, or NULL if it could not be written.
   */
  protected function writeDetails($migration_id) {
    $path = \Drupal::service('file_system')->getTempDirectory() . "/{$migration_id}_" . date('Ymd_His') . '.csv';
    if (!$handle = fopen($path, 'w')) {
      return NULL;
    }
    fputcsv($handle, [
      'key',
      'outcome',
      'title',
      'year',
      'match_kind',
      'contributor_name',
      'confidence',
      'matched_type',
      'matched_id',
      'matched_label',
    ]);
    foreach ($this->details as $line) {
      fputcsv($handle, $line);
    }
    fclose($handle);
    return $path;
  }

  /**
   * Print totals and notices; write skipped or flagged rows to a CSV.
   *
   * @param \Drupal\migrate\Event\MigrateImportEvent $event
   *   The post-import event.
   */
  public function onPostImport(MigrateImportEvent $event) {
    if (!str_starts_with($event->getMigration()->id(), self::MIGRATION_PREFIX)) {
      return;
    }

    echo "\n" . $event->getMigration()->id() . ":\n";
    echo "  Skipped (already in NBBIB):                   {$this->counts['skipped']}\n";
    echo "  Imported unpublished (possible duplicates):   {$this->counts['unpublished']}\n";
    echo "  Imported published (no possible duplicates):  {$this->counts['published']}\n";
    if ($this->details) {
      $path = $this->writeDetails($event->getMigration()->id());
      echo $path ? "  Details (one line per match): $path\n" : "  [ERROR] Could not write the details CSV.\n";
    }
    $this->addMenuLink();
    if ($this->report) {
      echo "\n  Notices:\n";
      foreach ($this->report as $line) {
        echo "  - $line\n";
      }
    }
    $this->details = [];
    $this->report = [];
    $this->counts = array_fill_keys(array_keys($this->counts), 0);
  }

  /**
   * Add the NBLE collection to the main menu's Collections, if not there yet.
   *
   * Runs after every import but adds the link once; an editor may then move,
   * rename or disable it like any other menu link.
   */
  protected function addMenuLink() {
    $name = self::getMigrations()[self::MIGRATION_PREFIX . '1_journal_articles'];
    $ids = $this->typeManager->getStorage('yabrm_collection')->getQuery()
      ->accessCheck(FALSE)
      ->condition('name', $name)
      ->range(0, 1)
      ->execute();
    if (!$ids) {
      return;
    }

    $uri = 'entity:yabrm_collection/' . reset($ids);
    $storage = $this->typeManager->getStorage('menu_link_content');
    if ($storage->loadByProperties(['menu_name' => 'main', 'link.uri' => $uri])) {
      return;
    }

    $storage->create([
      'title' => $name,
      'description' => $name,
      'menu_name' => 'main',
      'parent' => 'nbbib_core.collections',
      'link' => ['uri' => $uri],
      // Between "NB Authors' Archival Papers" (30) and "New Brunswick
      // Imprints" (40), as set in nbbib_core.links.menu.yml.
      'weight' => 35,
      'expanded' => FALSE,
      'enabled' => TRUE,
    ])->save();
    $this->report[] = "Added \"$name\" to the Collections menu.";
  }

  /**
   * Find the existing reference most likely to duplicate a row.
   *
   * Confidence is 80% title similarity (minus 5% per year of difference) and
   * 20% the share of the row's last names found among the reference's.
   *
   * @param string $title
   *   The row title.
   * @param string $year
   *   The row publication year.
   * @param string[] $names
   *   The row contributor names.
   * @param string|null $self
   *   "type:id" of the row's own reference, if already imported.
   *
   * @return array|null
   *   Match with confidence, identical, type, id, label; or NULL.
   */
  protected function findReference($title, $year, array $names, $self) {
    $this->loadReferences();
    $strict = $this->strictKey($title);
    $fuzzy = $this->fuzzyTitle($title);
    $row_names = $this->nameSet($names);
    $best = NULL;

    // Without a year, compare only with references that have none (stored
    // under 0 by loadReferences()).
    $row_year = ctype_digit((string) $year) ? (int) $year : 0;
    $years = $row_year ? [$row_year, $row_year - 1, $row_year + 1] : [0];

    foreach ($years as $y) {
      foreach ($this->references[$y] ?? [] as [$type, $id, $ref_title, $ref_strict, $ref_fuzzy]) {
        $title_score = $this->similarity($fuzzy, $ref_fuzzy) - 0.05 * abs($y - $row_year);
        if ($title_score < self::TITLE_MIN || "$type:$id" === $self) {
          continue;
        }

        $ref_names = $this->nameSet($this->referenceNames($type, $id));
        $identical = $strict === $ref_strict && $y === $row_year && $row_names == $ref_names;
        $confidence = $identical ? 1.0 : min(0.99, 0.8 * $title_score + 0.2 * $this->nameOverlap($row_names, $ref_names));

        if ($confidence >= self::FLAG_MIN && (!$best || $confidence > $best['confidence'])) {
          $best = [
            'confidence' => $confidence,
            'identical' => $identical,
            'type' => $type,
            'id' => $id,
            'label' => $y ? "$ref_title ($y)" : "$ref_title (no year)",
          ];
        }
      }
    }

    return $best;
  }

  /**
   * Find an existing contributor a new name would probably duplicate.
   *
   * Names already used as a zotero_name are linked on save, so they are not
   * checked. Others match on a similar last name (at least 80%) and a
   * compatible first name (same initial, or one contained in the other).
   *
   * @param string $name
   *   The contributor name, as "Last, First" or an institution name.
   *
   * @return array|null
   *   Match with confidence, type, id, label; or NULL.
   */
  protected function findContributor($name) {
    $this->loadContributors();
    if (isset($this->contributors['exact'][$name])) {
      return NULL;
    }

    [$last, $first] = $this->splitName($name);
    $best = NULL;

    foreach ($this->contributors['bucket'][substr($last, 0, 1)] ?? [] as [$id, $label, $c_last, $c_first]) {
      $last_score = $this->similarity($last, $c_last);
      // One first name within the other: A./Antonine, Fred/Frederick, and
      // (3+ letters) Bliss/William Bliss.
      $contained = $first && $c_first && (str_starts_with($first, $c_first) || str_starts_with($c_first, $first)
        || (min(strlen($first), strlen($c_first)) >= 3 && (str_contains($first, $c_first) || str_contains($c_first, $first))));
      if ($last_score < 0.8 || ($first && $c_first && $first[0] !== $c_first[0] && !$contained)) {
        continue;
      }

      if ($first === $c_first) {
        $first_score = 1.0;
      }
      elseif ($contained) {
        $first_score = 0.9;
      }
      else {
        $first_score = $this->similarity($first, $c_first);
      }

      $confidence = min(0.99, 0.7 * $last_score + 0.3 * $first_score);
      if ($confidence >= self::FLAG_MIN && (!$best || $confidence > $best['confidence'])) {
        $best = [
          'confidence' => $confidence,
          'type' => 'yabrm_contributor',
          'id' => $id,
          'label' => $label,
        ];
      }
    }

    return $best;
  }

  /**
   * Build a migration note line.
   *
   * @param float $confidence
   *   The confidence, 0 to 1.
   * @param string $text
   *   The explanation (safe HTML).
   * @param array $match
   *   The match, with type, id and label.
   *
   * @return string
   *   E.g. "92%: Possible duplicate of <a href="...">Title (1985)</a>".
   */
  protected function note($confidence, $text, array $match) {
    $url = Url::fromRoute("entity.{$match['type']}.canonical", [$match['type'] => $match['id']])->toString();
    return round($confidence * 100) . "%: $text <a href=\"" . Html::escape($url) . '">' . Html::escape($match['label']) . '</a>';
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

  /**
   * Load title and year of all existing references once.
   */
  protected function loadReferences() {
    if ($this->references !== NULL) {
      return;
    }

    $this->references = [];
    $types = array_unique(array_merge(array_values(self::getZoteroTypeMappings()), ['yabrm_periodical']));

    foreach ($types as $type) {
      $result = $this->database->select($type, 'r')
        ->fields('r', ['id', 'title', 'publication_year'])
        ->execute();

      foreach ($result as $record) {
        $title = $record->title ?? '';
        $this->references[(int) $record->publication_year][] = [
          $type,
          $record->id,
          $title,
          $this->strictKey($title),
          $this->fuzzyTitle($title),
        ];
      }
    }
  }

  /**
   * Load all existing contributors once.
   */
  protected function loadContributors() {
    if ($this->contributors !== NULL) {
      return;
    }

    $this->contributors = ['exact' => [], 'bucket' => []];
    $result = $this->database->select('yabrm_contributor', 'c')
      ->fields('c', ['id', 'zotero_name', 'name'])
      ->execute();

    foreach ($result as $record) {
      $label = trim($record->zotero_name ?: $record->name ?? '');
      if ($label === '') {
        continue;
      }
      if ($record->zotero_name) {
        $this->contributors['exact'][trim($record->zotero_name)] = TRUE;
      }
      [$last, $first] = $this->splitName($label);
      $this->contributors['bucket'][substr($last, 0, 1)][] = [$record->id, $label, $last, $first];
    }
  }

  /**
   * Get the contributor names of a reference.
   *
   * @param string $type
   *   The reference entity type.
   * @param int $id
   *   The reference ID.
   *
   * @return string[]
   *   The contributors' zotero_name (or name).
   */
  protected function referenceNames($type, $id) {
    $names = [];
    $reference = $this->typeManager->getStorage($type)->load($id);

    foreach ($reference ? $reference->get('contributors')->referencedEntities() : [] as $paragraph) {
      if ($person = $paragraph->get('field_yabrm_contributor_person')->entity) {
        $names[] = $person->getZoteroName() ?: $person->getName();
      }
    }

    return $names;
  }

  /**
   * Normalize names into a sorted set of "last|first" keys.
   *
   * @param string[] $names
   *   Contributor names.
   *
   * @return string[]
   *   Unique sorted keys.
   */
  protected function nameSet(array $names) {
    $set = array_unique(array_map(fn($name) => implode('|', $this->splitName($name)), array_filter($names)));
    sort($set);
    return $set;
  }

  /**
   * Share of a row's last names similar to one of a reference's.
   *
   * @param string[] $row_names
   *   The row's name keys.
   * @param string[] $ref_names
   *   The reference's name keys.
   *
   * @return float
   *   0 to 1; 0.5 when either side has no names.
   */
  protected function nameOverlap(array $row_names, array $ref_names) {
    if (!$row_names || !$ref_names) {
      return 0.5;
    }

    $ref_lasts = array_map(fn($key) => strstr($key, '|', TRUE), $ref_names);
    $found = 0;
    foreach ($row_names as $key) {
      $last = strstr($key, '|', TRUE);
      foreach ($ref_lasts as $ref_last) {
        if ($this->similarity($last, $ref_last) >= 0.8) {
          $found++;
          break;
        }
      }
    }

    return $found / count($row_names);
  }

  /**
   * Split and normalize a name into last and first name.
   *
   * @param string $name
   *   "Last, First" or an institution name.
   *
   * @return string[]
   *   [last, first], ASCII lowercase letters only; "Mc" becomes "mac".
   */
  protected function splitName($name) {
    [$last, $first] = array_pad(explode(',', $name, 2), 2, '');
    $last = preg_replace('/^mc/', 'mac', $this->ascii($last));
    return [$last, $this->ascii($first)];
  }

  /**
   * Key for identical titles: lowercase letters and digits only.
   *
   * @param string $title
   *   The title.
   *
   * @return string
   *   The key (accents kept).
   */
  protected function strictKey($title) {
    return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($title));
  }

  /**
   * Normalize a title for fuzzy comparison.
   *
   * @param string $title
   *   The title.
   *
   * @return string
   *   ASCII lowercase letters and digits, without a leading article.
   */
  protected function fuzzyTitle($title) {
    $title = $this->transliteration->transliterate(mb_strtolower(trim($title)), 'en');
    $title = preg_replace("/^(the|an?|la|le|les|l')\s+/", '', $title);
    return preg_replace('/[^a-z0-9]+/', '', $title);
  }

  /**
   * Transliterate to lowercase ASCII letters only.
   *
   * @param string $text
   *   The text.
   *
   * @return string
   *   The normalized text.
   */
  protected function ascii($text) {
    return preg_replace('/[^a-z]+/', '', strtolower($this->transliteration->transliterate($text, 'en')));
  }

  /**
   * Similarity of two strings from their Levenshtein distance.
   *
   * @param string $a
   *   A string.
   * @param string $b
   *   Another string.
   *
   * @return float
   *   0 to 1.
   */
  protected function similarity($a, $b) {
    $max = max(strlen($a), strlen($b));
    return $max ? 1 - levenshtein($a, $b) / $max : 1.0;
  }

}
