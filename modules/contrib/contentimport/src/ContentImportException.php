<?php

declare(strict_types=1);

namespace Drupal\contentimport;

/**
 * Thrown when a CSV row cannot be imported.
 *
 * The message is shown to the person running the import, so it is created
 * from already translated markup.
 */
class ContentImportException extends \RuntimeException {

  /**
   * Creates an exception from a translated, user-facing message.
   *
   * @param \Stringable|string $message
   *   The translated message.
   *
   * @return static
   *   The exception.
   */
  public static function fromMarkup(\Stringable|string $message): static {
    return new static((string) $message);
  }

}
