<?php

/**
 * @file
 * Post update module.
 */

use Drupal\single_content_sync\ImportFileManager;

/**
 * Force clear cache.
 */
function single_content_sync_post_update_cache_clear_injected_services_1_4_7() {
}

/**
 * Force clear cache because of new DI to existing service.
 */
function single_content_sync_post_update_cache_clear_injected_services_1_4_9() {
}

/**
 * Configure secure file imports and rebuild the service container.
 */
function single_content_sync_post_update_secure_file_imports() {
  $config = \Drupal::configFactory()->getEditable('single_content_sync.settings');
  if ($config->get('trusted_file_hosts') === NULL) {
    $config->set('trusted_file_hosts', []);
  }
  if ($config->get('allowed_file_extensions') === NULL) {
    $config->set('allowed_file_extensions', ImportFileManager::DEFAULT_EXTENSIONS);
  }
  $config->save();
}
