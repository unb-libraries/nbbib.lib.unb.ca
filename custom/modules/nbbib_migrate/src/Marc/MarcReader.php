<?php

namespace Drupal\nbbib_migrate\Marc;

/**
 * Reads binary MARC 21 (ISO 2709) files into plain arrays.
 *
 * Each record is ['leader' => string, 'fields' => [...]]. A field is
 * ['tag' => '245', 'ind' => '10', 'sub' => [['a', 'Title'], ['b', '...']]],
 * or ['tag' => '001', 'data' => '...'] for control fields (00X).
 *
 * Records are expected in UTF-8 (leader/09 = 'a'), as WorldCat exports are.
 */
class MarcReader {

  const RECORD_END = "\x1D";
  const FIELD_END = "\x1E";
  const SUBFIELD = "\x1F";

  /**
   * Read all records of a MARC file.
   *
   * @param string $path
   *   The .mrc file.
   *
   * @return array[]
   *   The records, in file order.
   *
   * @throws \RuntimeException
   *   If the file cannot be read or a record is malformed.
   */
  public static function readFile($path) {
    $data = @file_get_contents($path);
    if ($data === FALSE) {
      throw new \RuntimeException("Cannot read MARC file $path");
    }

    $records = [];
    foreach (explode(self::RECORD_END, $data) as $n => $raw) {
      if (trim($raw) === '') {
        continue;
      }
      $records[] = self::parseRecord($raw, $n + 1);
    }
    return $records;
  }

  /**
   * Parse one record (without its record terminator).
   *
   * @param string $raw
   *   The raw record.
   * @param int $n
   *   The record's position in the file, for error messages.
   *
   * @return array
   *   The record.
   */
  protected static function parseRecord($raw, $n) {
    $leader = substr($raw, 0, 24);
    $base = (int) substr($leader, 12, 5);
    if (strlen($leader) < 24 || $base < 25 || $base > strlen($raw)) {
      throw new \RuntimeException("Malformed MARC record #$n");
    }

    $directory = substr($raw, 24, $base - 25);
    $fields = [];

    for ($i = 0; $i + 12 <= strlen($directory); $i += 12) {
      $tag = substr($directory, $i, 3);
      $length = (int) substr($directory, $i + 3, 4);
      $start = (int) substr($directory, $i + 7, 5);
      $value = rtrim(substr($raw, $base + $start, $length), self::FIELD_END);

      if (str_starts_with($tag, '00')) {
        $fields[] = ['tag' => $tag, 'data' => $value];
        continue;
      }

      $parts = explode(self::SUBFIELD, $value);
      $field = ['tag' => $tag, 'ind' => substr(array_shift($parts), 0, 2), 'sub' => []];
      foreach ($parts as $part) {
        if ($part !== '') {
          $field['sub'][] = [substr($part, 0, 1), substr($part, 1)];
        }
      }
      $fields[] = $field;
    }

    return ['leader' => $leader, 'fields' => $fields];
  }

}
