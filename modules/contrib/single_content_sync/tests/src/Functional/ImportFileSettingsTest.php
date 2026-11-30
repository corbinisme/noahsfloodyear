<?php

namespace Drupal\Tests\single_content_sync\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests configuration of file import restrictions.
 *
 * @group single_content_sync
 */
#[RunTestsInSeparateProcesses]
class ImportFileSettingsTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['single_content_sync', 'node'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Administrators can configure exact hosts and extensions without wildcards.
   */
  public function testFileImportSettings(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer single content sync']));
    $this->drupalGet('/admin/config/content/single-content-sync');
    $this->assertSession()->fieldValueEquals('trusted_file_hosts', '');
    $this->submitForm([
      'trusted_file_hosts' => "SOURCE.example\nsource.example\nmedia.example",
      'allowed_file_extensions' => 'JPG pdf txt',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $config = $this->config('single_content_sync.settings');
    $this->assertSame(['source.example', 'media.example'], $config->get('trusted_file_hosts'));
    $this->assertSame('jpg pdf txt', $config->get('allowed_file_extensions'));

    $this->submitForm([
      'trusted_file_hosts' => '*.example.com',
      'allowed_file_extensions' => '*.php',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('Enter exact hostnames without URLs, ports, or wildcards.');
    $this->assertSession()->pageTextContains('Enter space-separated file extensions without dots or wildcards.');
    $this->assertSame(['source.example', 'media.example'], $this->config('single_content_sync.settings')->get('trusted_file_hosts'));
  }

}
