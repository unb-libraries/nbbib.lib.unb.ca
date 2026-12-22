<?php

namespace Drupal\nbbib_migrate\Marc;

/**
 * Maps MARC 21 records to the row properties of NBBIB's Zotero migrations.
 *
 * Rows use the same property names as the Zotero CSV migrations (key,
 * item_type, title, author, publication_date, ...), so the migrations'
 * process sections and event subscribers handle them unchanged.
 *
 * All knowledge of the MARC export lives here: when the export changes,
 * change this class.
 */
class MarcRecordMapper {

  // Leader/06 values of holdings records.
  const HOLDINGS_TYPES = ['u', 'v', 'x', 'y'];

  // Archive (nbbib_archives term) of references with UNB holdings.
  const HOLDINGS_ARCHIVE = 'UNB';

  // Added entries (700/710) with these relators are not contributors.
  const SKIP_RELATORS = '/\b(pbl|publisher|prt|printer|bsl|bookseller|dst|distributor|mfr|manufacturer)\b/';

  // Words whose final period is kept by clean().
  const ABBREVIATIONS = '/\b(inc|ltd|co|corp|bros|pub|publ|ed|eds|jr|sr|st|ste|etc|no|ill|illus|ca)\.$/i';

  /**
   * Whether a record is a holdings record.
   *
   * @param array $record
   *   A record from MarcReader.
   *
   * @return bool
   *   TRUE for holdings records.
   */
  public static function isHoldings(array $record) {
    return in_array(substr($record['leader'], 6, 1), self::HOLDINGS_TYPES, TRUE);
  }

  /**
   * The record's control number (001).
   *
   * @param array $record
   *   A record.
   *
   * @return string
   *   The 001 value, trimmed.
   */
  public static function controlNumber(array $record) {
    return trim(self::control($record, '001'));
  }

  /**
   * The bibliographic record a holdings record belongs to (004).
   *
   * @param array $record
   *   A holdings record.
   *
   * @return string
   *   The bib's 001.
   */
  public static function holdingsBibId(array $record) {
    return trim(self::control($record, '004'));
  }

  /**
   * The record's jurisdiction statements (593 $a).
   *
   * @param array $record
   *   A bibliographic record.
   *
   * @return string[]
   *   E.g. ['Jurisdiction: New Brunswick'].
   */
  public static function jurisdictions(array $record) {
    return self::values($record, '593', 'a');
  }

  /**
   * Map a bibliographic record and its holdings to a migration row.
   *
   * @param array $bib
   *   The bibliographic record.
   * @param array[] $holdings
   *   Its holdings records.
   *
   * @return array
   *   Row properties.
   */
  public static function map(array $bib, array $holdings = []) {
    $type = self::itemType($bib);
    $year = self::year($bib);
    $names = self::names($bib, $type);
    $publication = self::publicationField($bib);
    $host = self::field($bib, '773');

    $row = [
      'key' => self::controlNumber($bib),
      'item_type' => $type,
      'title' => self::title($bib),
      'short_title' => self::clean(self::value($bib, '246', 'a')),
      'publication_date' => $year,
      'src_publication_year' => $year,
      'publisher' => self::clean(self::sub($publication, 'b')),
      'place' => self::clean(self::sub($publication, 'a')),
      'edition' => self::clean(self::value($bib, '250', 'a')),
      'num_pages' => self::pages($bib),
      'isbn' => self::isbn($bib),
      'issn' => self::clean(self::value($bib, '022', 'a')),
      'series' => self::clean(self::value($bib, '490', 'a') ?: self::value($bib, '830', 'a')),
      'series_number' => self::clean(self::value($bib, '490', 'v') ?: self::value($bib, '830', 'v')),
      'language' => self::language($bib),
      'extra' => ($oclc = self::oclc($bib)) ? "OCLC: $oclc" : '',
      'library_catalog' => 'WorldCat',
      'url' => self::value($bib, '856', 'u'),
      'abstract_note' => self::abstract($bib),
      'publication_title' => self::clean(self::sub($host, 't')),
      'conference_name' => self::clean(self::value($bib, '111', 'a') ?: self::value($bib, '711', 'a')),
      'thesis_type' => self::clean(self::value($bib, '502', 'b')),
    ] + $names;

    // Book sections and articles: volume, issue and pages from 773 $g.
    $related = self::sub($host, 'g');
    if (preg_match('/v(?:ol)?\.?\s*(\w+)/i', $related, $m)) {
      $row['volume'] = $m[1];
    }
    if (preg_match('/no\.?\s*(\w+)/i', $related, $m)) {
      $row['issue'] = $m[1];
    }
    if (preg_match('/p(?:p|ages?)?\.?\s*([\divxlc]+(?:\s*-\s*[\divxlc]+)?)/i', $related, $m)) {
      $row['pages'] = preg_replace('/\s+/', '', $m[1]);
    }

    return $row + self::holdings($holdings);
  }

  /**
   * Names of every row property map() can set, with labels.
   *
   * @return string[]
   *   Labels keyed by property.
   */
  public static function fields() {
    return [
      'key' => 'Control number (001)',
      'item_type' => 'Zotero item type (leader, 502, 111/711, 773, 008)',
      'title' => 'Title (245 $a $n $p : $b)',
      'short_title' => 'Variant title (246 $a)',
      'author' => 'Authors (100/110, 700/710 author or director)',
      'editor' => 'Editors (700/710 edt)',
      'translator' => 'Translators (700/710 trl)',
      'contributor' => 'Other contributors (700/710)',
      'book_author' => 'Host item author (773 $a)',
      'publication_date' => 'Publication year (264/260 $c, 008)',
      'src_publication_year' => 'Publication year (264/260 $c, 008)',
      'publisher' => 'Publisher (264/260 $b)',
      'place' => 'Place (264/260 $a)',
      'edition' => 'Edition (250 $a)',
      'num_pages' => 'Pages and physical description (300)',
      'isbn' => 'ISBN (020 $a, 13 digits preferred)',
      'issn' => 'ISSN (022 $a)',
      'series' => 'Series (490/830 $a)',
      'series_number' => 'Series number (490/830 $v)',
      'language' => 'Language code (041 $a, 008/35-37)',
      'extra' => 'OCLC number (035 (OCoLC), 001)',
      'library_catalog' => 'Library catalog',
      'url' => 'URL (856 $u)',
      'abstract_note' => 'Description (590 $a, 520 $a)',
      'publication_title' => 'Host item title (773 $t)',
      'volume' => 'Volume (773 $g)',
      'issue' => 'Issue (773 $g)',
      'pages' => 'Pages (773 $g)',
      'conference_name' => 'Conference (111/711 $a)',
      'thesis_type' => 'Degree (502 $b)',
      'call_number' => 'Call number of the preferred UNB copy (852 $k $h $i $m)',
      'archive_location' => 'Location of the preferred UNB copy (852 $c)',
      'archive' => 'Archive term for UNB holdings',
      'notes_private' => 'UNB copies: location, call number, notes (852, 876 $z)',
    ];
  }

  /**
   * Zotero item type, as filtered on by each migration.
   */
  protected static function itemType(array $bib) {
    $type = substr($bib['leader'], 6, 1);
    $level = substr($bib['leader'], 7, 1);
    $contents = substr(self::control($bib, '008'), 24, 4);

    if (in_array($type, ['g', 'k'], TRUE)) {
      return 'videoRecording';
    }
    if ($type === 'm' || $level === 'i') {
      return 'webpage';
    }
    if (self::field($bib, '502') || str_contains($contents, 'm')) {
      return 'thesis';
    }
    if (in_array($level, ['a', 'b'], TRUE) || self::field($bib, '773')) {
      // A component part: of a serial (ISSN or 'b') or of a book.
      $host = self::field($bib, '773');
      return ($level === 'b' || self::sub($host, 'x')) ? 'journalArticle' : 'bookSection';
    }
    if (self::field($bib, '111')) {
      return 'conferencePaper';
    }
    if (str_contains($contents, 't')) {
      return 'report';
    }
    return 'book';
  }

  /**
   * Title: 245 $a, $n, $p and ": $b", without ISBD punctuation.
   */
  protected static function title(array $bib) {
    $field = self::field($bib, '245');
    $title = self::clean(implode(' ', array_filter([
      self::sub($field, 'a'),
      self::sub($field, 'n'),
      self::sub($field, 'p'),
    ])));
    $subtitle = self::clean(self::sub($field, 'b'));
    return $subtitle !== '' ? "$title: $subtitle" : $title;
  }

  /**
   * Contributor names by role, as "Last, First; Last, First".
   */
  protected static function names(array $bib, $type) {
    $roles = ['author' => [], 'editor' => [], 'translator' => [], 'contributor' => [], 'book_author' => []];

    foreach (['100', '110'] as $tag) {
      foreach (self::dataFields($bib, $tag) as $field) {
        $roles['author'][] = self::name($field);
      }
    }

    foreach (['700', '710'] as $tag) {
      foreach (self::dataFields($bib, $tag) as $field) {
        $relator = strtolower(implode(' ', array_merge(self::subs($field, 'e'), self::subs($field, '4'))));
        // Name-title entries ($t) point to a related work, e.g. the original
        // of a translation; the trade (publisher, printer...) is not credited.
        if (self::sub($field, 't') || preg_match(self::SKIP_RELATORS, $relator)) {
          continue;
        }
        if (preg_match('/\b(edt|editor|ed\.)/', $relator)) {
          $role = 'editor';
        }
        elseif (preg_match('/\b(trl|translator|tr\.)/', $relator)) {
          $role = 'translator';
        }
        elseif (preg_match('/\b(aut|author)\b/', $relator)
          || ($type === 'videoRecording' && preg_match('/\b(drt|director)\b/', $relator))) {
          $role = 'author';
        }
        else {
          $role = 'contributor';
        }
        $roles[$role][] = self::name($field);
      }
    }

    if ($host_author = self::sub(self::field($bib, '773'), 'a')) {
      $roles['book_author'][] = self::cleanName($host_author);
    }

    return array_map(fn($names) => implode('; ', array_unique(array_filter($names))), $roles);
  }

  /**
   * A person (X00 $a) or organization (X10 $a $b) name.
   */
  protected static function name(array $field) {
    if (str_ends_with($field['tag'], '10')) {
      return self::cleanName(implode(' ', array_merge(self::subs($field, 'a'), self::subs($field, 'b'))));
    }
    return self::cleanName(self::sub($field, 'a'));
  }

  /**
   * Publication year: 264 (publication), 260, any 264, then 008/07-10.
   */
  protected static function year(array $bib) {
    $candidates = [self::sub(self::publicationField($bib), 'c')];
    foreach (self::dataFields($bib, '264') as $field) {
      $candidates[] = self::sub($field, 'c');
    }
    $candidates[] = substr(self::control($bib, '008'), 7, 4);

    foreach ($candidates as $text) {
      if (preg_match('/\b(1[5-9]\d\d|20\d\d)\b/', $text, $m)) {
        return $m[1];
      }
    }
    return '';
  }

  /**
   * The 264 publication statement (2nd indicator 1), else 260.
   */
  protected static function publicationField(array $bib) {
    foreach (self::dataFields($bib, '264') as $field) {
      if (substr($field['ind'], 1, 1) === '1') {
        return $field;
      }
    }
    return self::field($bib, '260') ?? self::field($bib, '264');
  }

  /**
   * Pages as "155//155 pages ; 22 cm", split by ReferenceMigrateEvent.
   *
   * Without a page count, the description goes to physical_description.
   */
  protected static function pages(array $bib) {
    $field = self::field($bib, '300');
    $description = self::clean(implode(' ', array_filter([
      self::sub($field, 'a'),
      self::sub($field, 'b'),
      self::sub($field, 'c'),
    ])));
    if ($description === '') {
      return '';
    }
    if (preg_match('/(\d+)\s*(?:unnumbered\s+)?(?:p\b|pages|leaves|pp)/i', $description, $m)) {
      return "{$m[1]}//$description";
    }
    return $description;
  }

  /**
   * ISBN without hyphens: the first 13-digit one, else the first.
   */
  protected static function isbn(array $bib) {
    $isbns = [];
    foreach (self::values($bib, '020', 'a') as $value) {
      if (preg_match('/[\dXx-]{10,17}/', $value, $m)) {
        $isbns[] = strtoupper(str_replace('-', '', $m[0]));
      }
    }
    foreach ($isbns as $isbn) {
      if (strlen($isbn) === 13) {
        return $isbn;
      }
    }
    return $isbns[0] ?? '';
  }

  /**
   * MARC language code: 041 $a, else 008/35-37.
   */
  protected static function language(array $bib) {
    $code = self::value($bib, '041', 'a') ?: substr(self::control($bib, '008'), 35, 3);
    $code = strtolower(substr(trim($code), 0, 3));
    return preg_match('/^[a-z]{3}$/', $code) ? $code : '';
  }

  /**
   * OCLC number without prefix or leading zeros: 035 (OCoLC), else 001.
   */
  protected static function oclc(array $bib) {
    foreach (self::values($bib, '035', 'a') as $value) {
      if (preg_match('/^\(OCoLC\)\D*0*(\d+)/', $value, $m)) {
        return $m[1];
      }
    }
    if (preg_match('/^(?:ocm|ocn|on)0*(\d+)/', self::controlNumber($bib), $m)) {
      return $m[1];
    }
    return '';
  }

  /**
   * Description: local 590 notes, else 520 summaries.
   *
   * 590 fields that only credit the source (with a $b, e.g. "OCLC Online
   * Computer Library Center Inc. $b portolan") are left out.
   */
  protected static function abstract(array $bib) {
    $notes = [];
    foreach (self::dataFields($bib, '590') as $field) {
      if (!self::sub($field, 'b') && ($text = trim(self::sub($field, 'a'))) !== '') {
        $notes[] = $text;
      }
    }
    if (!$notes) {
      $notes = array_filter(array_map('trim', self::values($bib, '520', 'a')));
    }
    return implode("\n\n", $notes);
  }

  /**
   * UNB holdings: preferred copy's call number and location, all copies.
   *
   * Special Collections copies are preferred; otherwise the file order.
   */
  protected static function holdings(array $holdings) {
    $copies = [];
    foreach ($holdings as $record) {
      $notes = array_filter(array_map(fn($note) => self::clean($note), self::values($record, '876', 'z')));
      foreach (self::dataFields($record, '852') as $field) {
        $copies[] = [
          'location' => trim(self::sub($field, 'c')),
          'call_number' => trim(preg_replace('/\s+/', ' ', implode(' ', array_filter([
            self::sub($field, 'k'),
            self::sub($field, 'h'),
            self::sub($field, 'i'),
            self::sub($field, 'm'),
          ])))),
          'copy' => trim(self::sub($field, 't')),
          'notes' => $notes,
        ];
      }
    }
    if (!$copies) {
      return ['call_number' => '', 'archive_location' => '', 'archive' => '', 'notes_private' => ''];
    }

    usort($copies, fn($a, $b) => (int) !str_contains($a['location'], 'SPEC') <=> (int) !str_contains($b['location'], 'SPEC'));

    $items = [];
    foreach ($copies as $copy) {
      $text = $copy['location'] ?: 'Unknown location';
      $text .= $copy['call_number'] ? " — {$copy['call_number']}" : '';
      $text .= $copy['copy'] ? " (copy {$copy['copy']})" : '';
      foreach ($copy['notes'] as $note) {
        $text .= ". $note";
      }
      $text .= preg_match('/[.!?]$/', $text) ? '' : '.';
      $items[] = '<li>' . htmlspecialchars($text, ENT_QUOTES) . '</li>';
    }

    return [
      'call_number' => $copies[0]['call_number'],
      'archive_location' => $copies[0]['location'],
      'archive' => self::HOLDINGS_ARCHIVE,
      'notes_private' => "<p>UNB Libraries holdings:</p>\n<ul>\n" . implode("\n", $items) . "\n</ul>",
    ];
  }

  /**
   * Trim ISBD punctuation and spaces around a value.
   */
  protected static function clean($text) {
    $text = trim(preg_replace('/\s+/u', ' ', (string) $text));
    $text = preg_replace('/^[\s\/:;,=.]+|[\s\/:;,=]+$/u', '', $text);
    // A final period, unless it ends an initial or abbreviation ("N.B.", "Inc.").
    if (str_ends_with($text, '.') && !preg_match('/\b\p{L}\.$/u', $text) && !preg_match(self::ABBREVIATIONS, $text)) {
      $text = substr($text, 0, -1);
    }
    return trim($text);
  }

  /**
   * Clean a name as "Last, First": a period only after a final initial.
   *
   * "Swanson, Pam." and "Swanson, Pam," both become "Swanson, Pam";
   * "Nowlan, Michael O" becomes "Nowlan, Michael O.".
   */
  protected static function cleanName($name) {
    $name = rtrim(self::clean($name), '.');
    return preg_match('/\b\p{Lu}$/u', $name) ? "$name." : $name;
  }

  /**
   * Data of the first control field with a tag.
   */
  protected static function control(array $record, $tag) {
    foreach ($record['fields'] as $field) {
      if ($field['tag'] === $tag) {
        return $field['data'] ?? '';
      }
    }
    return '';
  }

  /**
   * All data fields with a tag.
   */
  protected static function dataFields(array $record, $tag) {
    return array_values(array_filter($record['fields'], fn($field) => $field['tag'] === $tag && isset($field['sub'])));
  }

  /**
   * The first data field with a tag, or NULL.
   */
  protected static function field(array $record, $tag) {
    return self::dataFields($record, $tag)[0] ?? NULL;
  }

  /**
   * All values of a subfield in a field.
   */
  protected static function subs(?array $field, $code) {
    $values = [];
    foreach ($field['sub'] ?? [] as [$sub_code, $value]) {
      if ($sub_code === $code) {
        $values[] = $value;
      }
    }
    return $values;
  }

  /**
   * The first value of a subfield in a field, or ''.
   */
  protected static function sub(?array $field, $code) {
    return self::subs($field, $code)[0] ?? '';
  }

  /**
   * A subfield's values across all fields with a tag.
   */
  protected static function values(array $record, $tag, $code) {
    $values = [];
    foreach (self::dataFields($record, $tag) as $field) {
      $values = array_merge($values, self::subs($field, $code));
    }
    return $values;
  }

  /**
   * A subfield's first value in the first field with a tag, or ''.
   */
  protected static function value(array $record, $tag, $code) {
    return self::sub(self::field($record, $tag), $code);
  }

}
