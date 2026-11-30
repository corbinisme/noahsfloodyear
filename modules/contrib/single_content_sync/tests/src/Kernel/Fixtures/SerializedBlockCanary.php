<?php

declare(strict_types=1);

namespace Drupal\Tests\single_content_sync\Kernel\Fixtures;

/**
 * Test-only object used to detect an unrestricted unserialize().
 *
 * When an instance of this class is unserialized, __wakeup() flips a static
 * flag. The tests serialize one of these, place it where a block object would
 * live, and assert whether it is (or is not) reconstructed downstream. The
 * class itself is inert; it stands in for a real gadget object.
 */
class SerializedBlockCanary {

  /**
   * Set to TRUE the moment an instance is unserialized.
   */
  public static bool $reconstructed = FALSE;

  /**
   * Records that an instance was rebuilt from serialized bytes.
   */
  public function __wakeup(): void {
    self::$reconstructed = TRUE;
  }

}
