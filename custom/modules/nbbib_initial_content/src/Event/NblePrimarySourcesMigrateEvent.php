<?php

namespace Drupal\nbbib_initial_content\Event;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\migrate\Event\MigrateEvents;
use Drupal\migrate\Event\MigrateImportEvent;
use Drupal\migrate_plus\Event\MigrateEvents as MigratePlusEvents;
use Drupal\migrate_plus\Event\MigratePrepareRowEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Appends NBLE primary sources to the source field of matching contributors.
 */
class NblePrimarySourcesMigrateEvent implements EventSubscriberInterface {

  const MIGRATION_ID = 'nbbib_1001_nble_primary_sources';

  /**
   * Dependency injection for entity_type.manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $typeManager;

  /**
   * Rows that were skipped, as "reason: name (url)" strings.
   *
   * @var string[]
   */
  protected $skipped = [];

  /**
   * IDs of contributors already updated in this run.
   *
   * @var int[]
   */
  protected $updated = [];

  /**
   * Constructs a new NblePrimarySourcesMigrateEvent object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $type_manager
   *   Dependency injection for entity_type.manager.
   */
  public function __construct(EntityTypeManagerInterface $type_manager) {
    $this->typeManager = $type_manager;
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
   * Match the row to a contributor and append its primary sources.
   *
   * @param \Drupal\migrate_plus\Event\MigratePrepareRowEvent $event
   *   The prepare-row event.
   */
  public function onPrepareRow(MigratePrepareRowEvent $event) {
    if ($event->getMigration()->id() != self::MIGRATION_ID) {
      return;
    }

    $row = $event->getRow();
    $url = trim($row->getSourceProperty('url'));
    $name = trim($row->getSourceProperty('name'));
    $html = trim($row->getSourceProperty('primary_sources'));
    $label = "$name ($url)";

    // Match on NBLE URL first, then on the imported "Last, First" name.
    $storage = $this->typeManager->getStorage('yabrm_contributor');
    $http = preg_replace('/^https:/', 'http:', $url);
    $ids = $storage->getQuery()
      ->condition('nble_url.uri', [$url, "$url/", $http, "$http/"], 'IN')
      ->accessCheck(FALSE)
      ->execute();

    if (empty($ids)) {
      $ids = $storage->getQuery()
        ->condition('zotero_name', $name)
        ->accessCheck(FALSE)
        ->execute();
    }

    if (empty($ids)) {
      $this->skipped[] = "No match: $label";
      return;
    }
    if (count($ids) > 1) {
      $this->skipped[] = "Multiple matches (IDs " . implode(', ', $ids) . "): $label";
      return;
    }

    $id = reset($ids);
    if (in_array($id, $this->updated)) {
      $this->skipped[] = "Duplicate (contributor $id already updated): $label";
      return;
    }

    $contributor = $storage->load($id);
    $source = $contributor->get('source')->value ?? '';

    // Avoid appending twice if the migration is re-run.
    if (strpos($source, $html) !== FALSE) {
      $this->skipped[] = "Already appended (contributor $id): $label";
      return;
    }

    $contributor->set('source', [
      'value' => trim("$source\n$html"),
      'format' => $contributor->get('source')->format ?: 'unb_libraries',
    ]);
    $contributor->save();
    $this->updated[] = $id;
  }

  /**
   * Print the skipped rows.
   *
   * @param \Drupal\migrate\Event\MigrateImportEvent $event
   *   The post-import event.
   */
  public function onPostImport(MigrateImportEvent $event) {
    if ($event->getMigration()->id() != self::MIGRATION_ID) {
      return;
    }

    echo "\nNBLE primary sources: " . count($this->updated) . " contributors updated, " . count($this->skipped) . " rows skipped.\n";
    foreach ($this->skipped as $line) {
      echo "  - $line\n";
    }
  }

}
