<?php

namespace Drupal\nbbib_migrate\Event;

use Drupal\migrate\Row;

/**
 * WorldCat migrations (Zotero export of WorldCat records).
 *
 * Uses the shared duplicate check as is, and notes the provenance.
 */
class WorldcatMigrateEvent extends DuplicateCheckMigrateEvent {

  const MIGRATION_PREFIX = 'nbbib_19_worldcat_';

  // After "Religion" (50).
  const MENU_WEIGHT = 60;

  const WORLDCAT_NOTE = 'Reference retrieved from WorldCat';

  /**
   * {@inheritdoc}
   */
  protected function provenanceNotes(Row $row) {
    return [self::WORLDCAT_NOTE];
  }

}
