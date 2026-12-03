<?php

declare(strict_types=1);

namespace Drupal\Tests\contentimport\Kernel;

use Drupal\contentimport\ContentImporter;
use Drupal\contentimport\ContentImportException;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\field\Traits\EntityReferenceFieldCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the content importer service.
 *
 * @group contentimport
 */
#[Group('contentimport')]
#[RunTestsInSeparateProcesses]
class ContentImporterTest extends KernelTestBase {

  use EntityReferenceFieldCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'filter',
    'text',
    'file',
    'image',
    'taxonomy',
    'datetime',
    'contentimport',
  ];

  /**
   * The importer under test.
   */
  protected ContentImporter $importer;

  /**
   * Permissions of the default importing user.
   */
  protected const PERMISSIONS = [
    'access content',
    'create article content',
    'edit any article content',
    'create terms in tags',
    'create terms in colors',
    'use text format full_html',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('file');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'filter', 'node']);

    FilterFormat::create(['format' => 'full_html', 'name' => 'Full HTML', 'weight' => 1])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    foreach (['tags', 'colors', 'secret'] as $vid) {
      Vocabulary::create(['vid' => $vid, 'name' => ucfirst($vid)])->save();
    }

    $this->createEntityReferenceField('node', 'article', 'field_tags', 'Tags', 'taxonomy_term', 'default', ['target_bundles' => ['tags' => 'tags']], -1);
    $this->createEntityReferenceField('node', 'article', 'field_multi', 'Multi', 'taxonomy_term', 'default', [
      'target_bundles' => ['tags' => 'tags', 'colors' => 'colors'],
    ], -1);
    $this->createEntityReferenceField('node', 'article', 'field_people', 'People', 'user', 'default', [], -1);
    $this->createField('field_text', 'text_long');
    $this->createField('field_flag', 'boolean');
    $this->createField('field_date', 'datetime', ['datetime_type' => 'date']);
    $this->createField('field_image', 'image');

    // Make sure the importing user is never user 1, which bypasses access.
    if (!User::load(1)) {
      User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();
    }
    $this->setUpCurrentUser([], self::PERMISSIONS);
    $this->importer = $this->container->get('contentimport.importer');
  }

  /**
   * Creates a configurable field on the article content type.
   */
  protected function createField(string $name, string $type, array $storage_settings = []): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'type' => $type,
      'settings' => $storage_settings,
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => $name,
    ])->save();
  }

  /**
   * Loads a user by email address.
   */
  protected function loadUserByMail(string $mail): ?User {
    $users = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['mail' => $mail]);
    $user = reset($users);
    return $user ?: NULL;
  }

  /**
   * Tests header normalization and validation.
   */
  public function testHeader(): void {
    $header = $this->importer->normalizeHeader(["\xEF\xBB\xBFTitle", ' LangCode ', 'field_tags', 'unknown']);
    $this->assertSame(['title', 'langcode', 'field_tags', 'unknown'], $header);
    $this->assertSame([], $this->importer->validateHeader($header, ContentImporter::MODE_CREATE));
    $this->assertNotEmpty($this->importer->validateHeader($header, ContentImporter::MODE_UPDATE), 'Update requires nodeid.');
    $this->assertNotEmpty($this->importer->validateHeader(['title', 'title'], ContentImporter::MODE_CREATE), 'Duplicates are rejected.');
    $this->assertSame(['unknown'], $this->importer->getIgnoredColumns($header, 'article'));
    $sample = $this->importer->getSampleHeader('article', ContentImporter::MODE_UPDATE);
    $this->assertSame(['nodeid', 'title', 'langcode'], array_slice($sample, 0, 3));
    $this->assertEqualsCanonicalizing(
      [
        'field_tags',
        'field_multi',
        'field_people',
        'field_text',
        'field_flag',
        'field_date',
        'field_image',
      ],
      array_slice($sample, 3),
    );
  }

  /**
   * Tests creating a node from a row.
   */
  public function testCreate(): void {
    $result = $this->importer->importRow([
      'title' => 'Hello',
      'langcode' => '',
      'field_tags' => 'Apple, Banana',
      'field_text' => '<p>Hi</p>',
      'field_flag' => 'Yes',
      'field_date' => '2025-03-15',
    ], 'article', ContentImporter::MODE_CREATE, ['text_format' => 'full_html']);

    $this->assertSame('created', $result['operation']);
    $node = Node::load($result['nid']);
    $this->assertSame('Hello', $node->label());
    $this->assertSame('en', $node->language()->getId());
    $this->assertCount(2, $node->get('field_tags'));
    $this->assertSame('tags', $node->get('field_tags')->entity->bundle());
    $this->assertSame('full_html', $node->get('field_text')->format);
    $this->assertSame('1', (string) $node->get('field_flag')->value);
    $this->assertSame('2025-03-15', $node->get('field_date')->value);
    $this->assertSame('0', (string) $node->get('promote')->value);
    $this->assertEquals($this->container->get('current_user')->id(), $node->getOwnerId());
  }

  /**
   * Tests that rows without a title are rejected when creating.
   */
  public function testCreateRequiresTitle(): void {
    $this->expectException(ContentImportException::class);
    $this->importer->importRow(['title' => ' '], 'article', ContentImporter::MODE_CREATE);
  }

  /**
   * Tests that vocabularies outside the field's targets are refused.
   */
  public function testVocabularyRestriction(): void {
    $result = $this->importer->importRow(['title' => 'Colors', 'field_multi' => 'colors:Red'], 'article', ContentImporter::MODE_CREATE, ['text_format' => 'full_html']);
    $node = Node::load($result['nid']);
    $this->assertSame('colors', $node->get('field_multi')->entity->bundle());

    try {
      $this->importer->importRow(['title' => 'Secret', 'field_multi' => 'secret:Hidden'], 'article', ContentImporter::MODE_CREATE);
      $this->fail('A vocabulary outside the target bundles was accepted.');
    }
    catch (ContentImportException) {
    }
    $terms = $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->loadByProperties(['vid' => 'secret']);
    $this->assertEmpty($terms, 'No term was created in a disallowed vocabulary.');
    $this->assertNull(Vocabulary::load('new_vocabulary'));
  }

  /**
   * Tests updating an existing node.
   */
  public function testUpdate(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Old', 'field_flag' => 1]);
    $node->save();

    $result = $this->importer->importRow([
      'nodeid' => (string) $node->id(),
      'title' => 'New',
      'field_flag' => '',
    ], 'article', ContentImporter::MODE_UPDATE);
    $this->assertSame('updated', $result['operation']);

    $node = Node::load($node->id());
    $this->assertSame('New', $node->label());
    $this->assertTrue($node->get('field_flag')->isEmpty(), 'An empty cell clears the field on update.');
  }

  /**
   * Tests that updates are limited to the selected content type and access.
   */
  public function testUpdateChecks(): void {
    $page = Node::create(['type' => 'page', 'title' => 'Page']);
    $page->save();
    try {
      $this->importer->importRow(['nodeid' => (string) $page->id(), 'title' => 'X'], 'article', ContentImporter::MODE_UPDATE);
      $this->fail('A node of another type was updated.');
    }
    catch (ContentImportException) {
    }

    $article = Node::create(['type' => 'article', 'title' => 'Article']);
    $article->save();
    $this->setUpCurrentUser([], ['access content', 'create article content']);
    $this->expectException(ContentImportException::class);
    $this->importer->importRow(['nodeid' => (string) $article->id(), 'title' => 'X'], 'article', ContentImporter::MODE_UPDATE);
  }

  /**
   * Tests that users cannot import with a text format they may not use.
   */
  public function testTextFormatAccess(): void {
    $this->setUpCurrentUser([], ['access content', 'create article content']);
    $this->assertArrayNotHasKey('full_html', $this->importer->getUsableFormats());

    $this->expectException(ContentImportException::class);
    $this->importer->importRow(['title' => 'X', 'field_text' => '<script>alert(1)</script>'], 'article', ContentImporter::MODE_CREATE, ['text_format' => 'full_html']);
  }

  /**
   * Tests image file name validation.
   */
  public function testImageFileNames(): void {
    foreach (['../../settings.php', 'sub/dir.jpg', '*.jpg', '.htaccess'] as $name) {
      try {
        $this->importer->importRow(['title' => 'Image', 'field_image' => $name], 'article', ContentImporter::MODE_CREATE);
        $this->fail(sprintf('Image name "%s" was accepted.', $name));
      }
      catch (ContentImportException) {
      }
    }

    $result = $this->importer->importRow(['title' => 'Missing image', 'field_image' => 'missing.jpg'], 'article', ContentImporter::MODE_CREATE);
    $this->assertNotEmpty($result['warnings']);
    $this->assertTrue(Node::load($result['nid'])->get('field_image')->isEmpty());
  }

  /**
   * Tests that missing users are only created when explicitly allowed.
   */
  public function testUserCreation(): void {
    $result = $this->importer->importRow(['title' => 'People', 'field_people' => 'new@example.com'], 'article', ContentImporter::MODE_CREATE, ['create_users' => TRUE]);
    $this->assertNotEmpty($result['warnings'], 'Without "administer users" no user is created.');
    $this->assertEmpty($this->loadUserByMail('new@example.com'));

    $this->setUpCurrentUser([], array_merge(self::PERMISSIONS, ['administer users']));
    $this->importer->importRow(['title' => 'People', 'field_people' => 'new@example.com'], 'article', ContentImporter::MODE_CREATE, ['create_users' => FALSE]);
    $this->assertEmpty($this->loadUserByMail('new@example.com'), 'The option is off by default.');

    $this->importer->importRow(['title' => 'People', 'field_people' => 'new@example.com'], 'article', ContentImporter::MODE_CREATE, ['create_users' => TRUE]);
    $user = $this->loadUserByMail('new@example.com');
    $this->assertNotEmpty($user);
    $this->assertTrue($user->isBlocked(), 'Created users are blocked.');
  }

}
