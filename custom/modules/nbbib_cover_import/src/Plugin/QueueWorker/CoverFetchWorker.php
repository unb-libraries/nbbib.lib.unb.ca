<?php

namespace Drupal\nbbib_cover_import\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\nbbib_cover_import\CoverFetcher;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Fetches the cover for one book per queue item.
 *
 * Items are book IDs queued by nbbib_cover_import_cron(). Requests are paced
 * by CoverFetcher, so each cron run handles roughly a dozen books.
 */
#[QueueWorker(
  id: 'nbbib_cover_import',
  title: new TranslatableMarkup('NBBIB cover import'),
  cron: ['time' => 60],
)]
class CoverFetchWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected CoverFetcher $fetcher,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('nbbib_cover_import.fetcher'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data) {
    if ($this->fetcher->processBook((int) $data) === CoverFetcher::SUSPEND) {
      // A source is refusing requests: keep the item and stop this run.
      throw new SuspendQueueException('A cover source is refusing requests.');
    }
    // FOUND, MISSING and RETRY all remove the item. A RETRY book has no
    // missing mark, so the next refill queues it again.
  }

}
