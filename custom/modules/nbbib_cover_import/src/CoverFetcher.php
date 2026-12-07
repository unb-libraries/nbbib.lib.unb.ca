<?php

namespace Drupal\nbbib_cover_import;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\yabrm\Entity\BookReference;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;

/**
 * Finds and attaches book covers from Google Books and Open Library.
 *
 * Runs from the cover fetch queue worker, never while rendering. A book is
 * marked as having no cover only when every source definitely answered that
 * it has none; refused or failed requests leave the book to be retried.
 */
class CoverFetcher {

  /**
   * The book got a cover.
   */
  const FOUND = 'found';

  /**
   * Every source answered that the book has no cover.
   */
  const MISSING = 'missing';

  /**
   * A request failed; the book should be tried again later.
   */
  const RETRY = 'retry';

  /**
   * A source is refusing requests; stop processing for now.
   */
  const SUSPEND = 'suspend';

  /**
   * Seconds before a book marked as missing is checked again.
   */
  const MISSING_RECHECK = 30 * 86400;

  /**
   * Minimum seconds between Open Library requests (limit: 100 per 5 minutes).
   */
  const OPEN_LIBRARY_INTERVAL = 4;

  /**
   * Minimum seconds between Google Books requests.
   */
  const GOOGLE_INTERVAL = 1;

  /**
   * Seconds to stop calling a source after it refuses a request.
   */
  const BACKOFF = [
    'google' => 3600,
    'openlibrary' => 600,
  ];

  /**
   * Downloads smaller than this are placeholders, not covers.
   */
  const MIN_IMAGE_BYTES = 1000;

  /**
   * Where cover files are stored.
   */
  const DIRECTORY = 'public://book_covers';

  public function __construct(
    protected ClientInterface $httpClient,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileSystemInterface $fileSystem,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Returns IDs of books that have an ISBN, no cover and are due a check.
   *
   * @param int $limit
   *   The most IDs to return.
   *
   * @return int[]
   *   Book IDs.
   */
  public function dueBookIds(int $limit): array {
    $query = $this->entityTypeManager->getStorage('yabrm_book')->getQuery()
      ->accessCheck(FALSE)
      ->exists('isbn')
      ->notExists('cover_image.target_id');
    // Values of 1-12 are month numbers from the old render-time import: they
    // are older than any threshold, so those books are checked again.
    $due = $query->orConditionGroup()
      ->notExists('ol_cover_missing')
      ->condition('ol_cover_missing', $this->time->getRequestTime() - self::MISSING_RECHECK, '<');
    return array_values($query->condition($due)
      ->sort('id')
      ->range(0, $limit)
      ->execute());
  }

  /**
   * Finds a cover for one book and attaches it.
   *
   * @param int $book_id
   *   The yabrm_book ID.
   *
   * @return string
   *   One of FOUND, MISSING, RETRY or SUSPEND.
   */
  public function processBook(int $book_id): string {
    $book = $this->entityTypeManager->getStorage('yabrm_book')->load($book_id);
    if (!$book instanceof BookReference || !empty($book->getCover())) {
      return self::FOUND;
    }

    $isbns = self::parseIsbns((string) $book->getIsbn());
    if (!$isbns) {
      return $this->markMissing($book);
    }

    // A cover file saved earlier needs no request: attach it.
    foreach ($isbns as $isbn) {
      if (file_exists($this->uri($isbn))) {
        $this->attach($book, $isbn, NULL);
        return self::FOUND;
      }
    }

    if ($this->backedOff('openlibrary') || $this->backedOff('google')) {
      return self::SUSPEND;
    }

    $uncertain = FALSE;
    foreach ($isbns as $isbn) {
      $candidates = [];
      foreach (['google', 'openlibrary'] as $source) {
        $result = $source == 'google' ? $this->fromGoogle($isbn) : $this->fromOpenLibrary($isbn);
        if ($result === self::SUSPEND) {
          return self::SUSPEND;
        }
        if ($result === self::RETRY) {
          $uncertain = TRUE;
        }
        elseif (is_array($result)) {
          $candidates[] = $result;
        }
      }
      if ($candidates) {
        // Keep the largest image, as the old import did.
        usort($candidates, fn($a, $b) => strlen($b['data']) <=> strlen($a['data']));
        $this->attach($book, $isbn, $candidates[0]);
        return self::FOUND;
      }
    }

    return $uncertain ? self::RETRY : $this->markMissing($book);
  }

  /**
   * Looks up a cover on Google Books.
   *
   * @return array|string|null
   *   An image ['data', 'url'], NULL if there is none, or RETRY or SUSPEND.
   */
  protected function fromGoogle(string $isbn): array|string|null {
    $key = Settings::get('nbbib_cover_import_google_books_key', '');
    if ($key === '') {
      // Keyless requests share one exhausted daily quota (NBBIB-638).
      return NULL;
    }
    $response = $this->request('google', 'https://www.googleapis.com/books/v1/volumes', [
      'query' => ['q' => "isbn:$isbn", 'key' => $key],
    ]);
    if (!is_array($response)) {
      // A 404 from the search endpoint is a failure, not "no cover".
      return $response ?? self::RETRY;
    }
    $data = json_decode($response['body'], TRUE);
    if (!is_array($data)) {
      return self::RETRY;
    }
    $links = $data['items'][0]['volumeInfo']['imageLinks'] ?? [];
    foreach (['extraLarge', 'large', 'medium', 'small', 'thumbnail'] as $size) {
      if (!empty($links[$size])) {
        $url = preg_replace('/^http:/', 'https:', $links[$size]);
        return $this->image($this->request('google', $url), $url);
      }
    }
    return NULL;
  }

  /**
   * Looks up a cover on Open Library.
   *
   * @return array|string|null
   *   An image ['data', 'url'], NULL if there is none, or RETRY or SUSPEND.
   */
  protected function fromOpenLibrary(string $isbn): array|string|null {
    // With default=false Open Library answers 404 when it has no cover.
    $url = "https://covers.openlibrary.org/b/isbn/$isbn-L.jpg";
    return $this->image($this->request('openlibrary', $url, ['query' => ['default' => 'false']]), $url);
  }

  /**
   * Turns an image request's result into a lookup result.
   *
   * @param array|string|null $response
   *   What request() returned.
   * @param string $url
   *   The image URL.
   *
   * @return array|string|null
   *   An image ['data', 'url'], NULL if there is none, or RETRY or SUSPEND.
   */
  protected function image(array|string|null $response, string $url): array|string|null {
    if (!is_array($response)) {
      return $response;
    }
    return strlen($response['body']) >= self::MIN_IMAGE_BYTES ? ['data' => $response['body'], 'url' => $url] : NULL;
  }

  /**
   * Sends a paced GET request.
   *
   * @return array|string|null
   *   ['body' => string] on success, NULL on 404, or RETRY or SUSPEND.
   */
  protected function request(string $source, string $url, array $options = []): array|string|null {
    $this->pace($source);
    $site_mail = $this->configFactory->get('system.site')->get('mail');
    $options += [
      'timeout' => 15,
      'connect_timeout' => 5,
      'headers' => [
        'User-Agent' => 'NBBIB cover import (Drupal)' . ($site_mail ? "; $site_mail" : ''),
      ],
    ];
    try {
      return ['body' => (string) $this->httpClient->request('GET', $url, $options)->getBody()];
    }
    catch (RequestException $e) {
      $status = $e->getResponse()?->getStatusCode();
      if ($status == 404) {
        return NULL;
      }
      if (in_array($status, [403, 429], TRUE)) {
        $this->state->set("nbbib_cover_import.backoff.$source", $this->time->getCurrentTime() + self::BACKOFF[$source]);
        $this->logger->warning('@source refused a request with HTTP @status; pausing it for @seconds seconds.', [
          '@source' => $source,
          '@status' => $status,
          '@seconds' => self::BACKOFF[$source],
        ]);
        return self::SUSPEND;
      }
      $this->logger->notice('@source request failed: @message', ['@source' => $source, '@message' => $e->getMessage()]);
      return self::RETRY;
    }
    catch (GuzzleException $e) {
      $this->logger->notice('@source request failed: @message', ['@source' => $source, '@message' => $e->getMessage()]);
      return self::RETRY;
    }
  }

  /**
   * Waits until the source's minimum interval since its last request passes.
   */
  protected function pace(string $source): void {
    $interval = $source == 'openlibrary' ? self::OPEN_LIBRARY_INTERVAL : self::GOOGLE_INTERVAL;
    $key = "nbbib_cover_import.last_request.$source";
    $wait = $this->state->get($key, 0) + $interval - microtime(TRUE);
    if ($wait > 0) {
      usleep((int) ($wait * 1000000));
    }
    $this->state->set($key, microtime(TRUE));
  }

  /**
   * Whether a source is still paused after refusing a request.
   */
  protected function backedOff(string $source): bool {
    return $this->state->get("nbbib_cover_import.backoff.$source", 0) > $this->time->getCurrentTime();
  }

  /**
   * Attaches a cover, saving the image first when one was downloaded.
   *
   * @param \Drupal\yabrm\Entity\BookReference $book
   *   The book.
   * @param string $isbn
   *   The ISBN the cover belongs to.
   * @param array|null $image
   *   A downloaded image ['data', 'url'], or NULL to use the file on disk.
   */
  protected function attach(BookReference $book, string $isbn, ?array $image): void {
    $uri = $this->uri($isbn);
    if ($image) {
      $directory = self::DIRECTORY;
      $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $this->fileSystem->saveData($image['data'], $uri, FileExists::Replace);
    }

    // A file on disk may have no File entity (NBBIB-637): create one.
    $file_storage = $this->entityTypeManager->getStorage('file');
    $files = $file_storage->loadByProperties(['uri' => $uri]);
    $file = reset($files);
    if (!$file) {
      $file = $file_storage->create(['uri' => $uri]);
      $file->setPermanent();
      $file->save();
    }

    $book->set('cover_image', [
      'target_id' => $file->id(),
      'alt' => 'Cover image for ISBN ' . $isbn,
    ]);
    $book->setCoverMissing(NULL);
    $book->save();
    $this->logger->notice('Attached cover for ISBN @isbn from @source.', [
      '@isbn' => $isbn,
      '@source' => $image['url'] ?? $uri,
    ]);
  }

  /**
   * Records that no source has a cover for the book.
   */
  protected function markMissing(BookReference $book): string {
    $book->setCoverMissing($this->time->getRequestTime());
    $book->save();
    return self::MISSING;
  }

  /**
   * The URI of the cover file for an ISBN.
   */
  protected function uri(string $isbn): string {
    return self::DIRECTORY . "/book_cover_$isbn.jpg";
  }

  /**
   * Extracts the 10- and 13-digit ISBNs from a comma-separated ISBN field.
   *
   * @return string[]
   *   The ISBNs, hyphens removed.
   */
  public static function parseIsbns(string $value): array {
    $parts = array_map('trim', explode(',', strtoupper(str_replace('-', '', $value))));
    return array_values(array_filter($parts, fn($part) => preg_match('/^(\d{9}[\dX]|\d{13})$/i', $part)));
  }

}
