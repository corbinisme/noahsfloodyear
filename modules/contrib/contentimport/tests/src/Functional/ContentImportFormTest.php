<?php

declare(strict_types=1);

namespace Drupal\Tests\contentimport\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the content import form.
 *
 * @group contentimport
 */
#[Group('contentimport')]
#[RunTestsInSeparateProcesses]
class ContentImportFormTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'contentimport'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
  }

  /**
   * Tests that the form and sample download need site configuration access.
   */
  public function testAccess(): void {
    $this->drupalLogin($this->drupalCreateUser(['access content', 'create article content']));
    $this->drupalGet('admin/config/content/contentimport');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('admin/config/content/contentimport/sample/article/create');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests downloading a sample and importing a CSV file.
   */
  public function testImport(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'administer site configuration',
      'access content',
      'access content overview',
      'create article content',
    ]));

    $this->drupalGet('admin/config/content/contentimport/sample/article/create');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderContains('Content-Type', 'text/csv');
    $this->assertSession()->responseContains('title,langcode,body');
    $this->drupalGet('admin/config/content/contentimport/sample/article/delete');
    $this->assertSession()->statusCodeEquals(404);

    $csv = $this->tempFilesDirectory . '/import.csv';
    file_put_contents($csv, "title,langcode,body,unknown_column\nFirst,en,<p>One</p>,x\nSecond,,Two,y\n,,No title,z\n");

    $this->drupalGet('admin/config/content/contentimport');
    $this->submitForm([
      'contentimport_contenttype' => 'article',
      'contentimport_importtype' => 'create',
      'files[csv_file]' => $csv,
    ], 'Import');

    $this->assertSession()->pageTextContains('unknown_column');
    $this->assertSession()->pageTextContains('Import finished: 2 created, 0 updated, 1 skipped.');
    $nodes = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties(['title' => 'First']);
    $this->assertCount(1, $nodes);

    // Nothing is written to the public files directory any more.
    $this->assertFileDoesNotExist('public://contentimportlog.txt');
    $this->assertFileDoesNotExist('public://article.csv');
  }

}
