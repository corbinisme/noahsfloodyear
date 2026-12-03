<?php

declare(strict_types=1);

namespace Drupal\contentimport;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\Core\Utility\Error;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Batch callbacks for importing a CSV file in chunks.
 */
final class ContentImportBatch {

  /**
   * Rows processed per batch request.
   */
  public const ROWS_PER_REQUEST = 25;

  /**
   * Maximum number of row messages kept in the batch results.
   */
  protected const MAX_MESSAGES = 100;

  /**
   * Batch operation: imports the next chunk of rows.
   *
   * @param int $fid
   *   The uploaded CSV file ID.
   * @param string $bundle
   *   The content type machine name.
   * @param string $mode
   *   One of the ContentImporter::MODE_* constants.
   * @param array $options
   *   Options passed to ContentImporter::importRow().
   * @param array|\ArrayAccess $context
   *   The batch context.
   */
  public static function process(int $fid, string $bundle, string $mode, array $options, &$context): void {
    /** @var \Drupal\contentimport\ContentImporter $importer */
    $importer = \Drupal::service('contentimport.importer');
    $logger = \Drupal::logger('contentimport');

    $file = \Drupal::entityTypeManager()->getStorage('file')->load($fid);
    $handle = $file ? @fopen($file->getFileUri(), 'r') : FALSE;
    if (!$handle) {
      $context['results']['errors'][] = (string) new TranslatableMarkup('The uploaded CSV file could not be opened.');
      $context['finished'] = 1;
      return;
    }

    if (!isset($context['sandbox']['offset'])) {
      $header = $importer->normalizeHeader(ContentImporter::readCsvRow($handle) ?: []);
      $offset = ftell($handle);
      $total = 0;
      while (ContentImporter::readCsvRow($handle) !== FALSE) {
        $total++;
      }
      $context['sandbox'] = [
        'header' => $header,
        'offset' => $offset,
        'line' => 1,
        'processed' => 0,
        'total' => $total,
      ];
      $context['results'] += [
        'fid' => $fid,
        'created' => 0,
        'updated' => 0,
        'skipped' => 0,
        'errors' => [],
        'warnings' => [],
        'dropped' => 0,
      ];
    }

    fseek($handle, $context['sandbox']['offset']);
    $header = $context['sandbox']['header'];
    $eof = FALSE;

    for ($i = 0; $i < self::ROWS_PER_REQUEST; $i++) {
      $data = ContentImporter::readCsvRow($handle);
      if ($data === FALSE) {
        $eof = TRUE;
        break;
      }
      $context['sandbox']['line']++;
      $context['sandbox']['processed']++;
      $line = $context['sandbox']['line'];

      // Skip blank lines.
      if ($data === [NULL]) {
        continue;
      }

      try {
        $result = $importer->importRow($importer->combineRow($header, $data), $bundle, $mode, $options);
        $context['results'][$result['operation']]++;
        foreach ($result['warnings'] as $warning) {
          self::addMessage($context, 'warnings', $line, $warning);
        }
      }
      catch (ContentImportException $e) {
        $context['results']['skipped']++;
        self::addMessage($context, 'errors', $line, $e->getMessage());
        $logger->warning('Row @line skipped: @message', ['@line' => $line, '@message' => $e->getMessage()]);
      }
      catch (\Exception $e) {
        $context['results']['skipped']++;
        self::addMessage($context, 'errors', $line, (string) new TranslatableMarkup('Unexpected error; see the site log.'));
        Error::logException($logger, $e, 'Row ' . $line . ': %type: @message in %function (line %line of %file).');
      }
    }

    $context['sandbox']['offset'] = ftell($handle);
    fclose($handle);

    $total = max(1, $context['sandbox']['total']);
    $processed = $context['sandbox']['processed'];
    $context['message'] = new TranslatableMarkup('Processed @processed of @total rows.', [
      '@processed' => min($processed, $total),
      '@total' => $total,
    ]);
    $context['finished'] = ($eof || $processed >= $total) ? 1 : $processed / $total;
  }

  /**
   * Batch finished callback.
   *
   * @param bool $success
   *   Whether the batch completed without a fatal error.
   * @param array $results
   *   The batch results.
   * @param array $operations
   *   Operations that did not run.
   * @param string $elapsed
   *   The elapsed time.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse|null
   *   A redirect to the content overview on success.
   */
  public static function finished(bool $success, array $results, array $operations, string $elapsed = ''): ?RedirectResponse {
    $messenger = \Drupal::messenger();

    if (!empty($results['fid'])) {
      $file = \Drupal::entityTypeManager()->getStorage('file')->load($results['fid']);
      if ($file && $file->isTemporary()) {
        $file->delete();
      }
    }

    if (!$success) {
      $messenger->addError(new TranslatableMarkup('The import did not finish. Check the site log for details.'));
      return NULL;
    }

    $messenger->addStatus(new TranslatableMarkup('Import finished: @created created, @updated updated, @skipped skipped.', [
      '@created' => $results['created'] ?? 0,
      '@updated' => $results['updated'] ?? 0,
      '@skipped' => $results['skipped'] ?? 0,
    ]));
    foreach ($results['errors'] ?? [] as $message) {
      $messenger->addError($message);
    }
    foreach ($results['warnings'] ?? [] as $message) {
      $messenger->addWarning($message);
    }
    if (!empty($results['dropped'])) {
      $messenger->addWarning(new TranslatableMarkup('@count more messages were not shown. Skipped rows are also listed in the site log.', ['@count' => $results['dropped']]));
    }

    return new RedirectResponse(Url::fromRoute('system.admin_content')->toString());
  }

  /**
   * Stores a row message, up to MAX_MESSAGES in total.
   *
   * @param array|\ArrayAccess $context
   *   The batch context.
   * @param string $type
   *   Either "errors" or "warnings".
   * @param int $line
   *   The CSV row number.
   * @param string $message
   *   The message.
   */
  protected static function addMessage(&$context, string $type, int $line, string $message): void {
    $stored = count($context['results']['errors']) + count($context['results']['warnings']);
    if ($stored >= self::MAX_MESSAGES) {
      $context['results']['dropped']++;
      return;
    }
    $context['results'][$type][] = (string) new TranslatableMarkup('Row @line: @message', [
      '@line' => $line,
      '@message' => $message,
    ]);
  }

}
