<?php

namespace Drupal\nbbib_migrate\Plugin\migrate\source;

use Drupal\migrate\Attribute\MigrateSource;
use Drupal\migrate\Plugin\migrate\source\SourcePluginBase;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\nbbib_migrate\Marc\MarcReader;
use Drupal\nbbib_migrate\Marc\MarcRecordMapper;

/**
 * Reads a binary MARC 21 export: one row per bibliographic record.
 *
 * Holdings records in the file are joined to their bibliographic record
 * (holdings 004 = bib 001). Rows use the Zotero CSV property names; see
 * MarcRecordMapper.
 *
 * Configuration:
 * - path: the .mrc file.
 * - jurisdiction: (optional) keep only records whose 593 jurisdiction
 *   mentions this text, e.g. "New Brunswick". Records without a 593 are kept.
 *
 * Example:
 * @code
 * source:
 *   plugin: marc
 *   path: /app/html/modules/custom/nbbib_migrate/data/marc/export.mrc
 *   jurisdiction: New Brunswick
 * @endcode
 */
#[MigrateSource('marc')]
class Marc extends SourcePluginBase {

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, MigrationInterface $migration) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $migration);
    if (empty($this->configuration['path'])) {
      throw new \InvalidArgumentException('The marc source plugin needs a path.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function __toString() {
    return $this->configuration['path'];
  }

  /**
   * {@inheritdoc}
   */
  public function getIds() {
    return ['key' => ['type' => 'string']];
  }

  /**
   * {@inheritdoc}
   */
  public function fields() {
    return MarcRecordMapper::fields();
  }

  /**
   * {@inheritdoc}
   */
  protected function initializeIterator() {
    $bibs = [];
    $holdings = [];

    foreach (MarcReader::readFile($this->configuration['path']) as $record) {
      if (MarcRecordMapper::isHoldings($record)) {
        $holdings[MarcRecordMapper::holdingsBibId($record)][] = $record;
      }
      elseif ($this->inJurisdiction($record)) {
        $bibs[] = $record;
      }
    }

    $rows = [];
    foreach ($bibs as $bib) {
      $rows[] = MarcRecordMapper::map($bib, $holdings[MarcRecordMapper::controlNumber($bib)] ?? []);
    }
    return new \ArrayIterator($rows);
  }

  /**
   * Whether a record passes the jurisdiction filter.
   *
   * @param array $record
   *   A bibliographic record.
   *
   * @return bool
   *   TRUE without a filter, without a 593, or when a 593 mentions it.
   */
  protected function inJurisdiction(array $record) {
    $wanted = trim($this->configuration['jurisdiction'] ?? '');
    $statements = MarcRecordMapper::jurisdictions($record);
    if ($wanted === '' || !$statements) {
      return TRUE;
    }
    foreach ($statements as $statement) {
      if (stripos($statement, $wanted) !== FALSE) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
