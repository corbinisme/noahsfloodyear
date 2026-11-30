<?php

namespace Drupal\Tests\single_content_sync\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\single_content_sync\ImportFileManager;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests untrusted imported file metadata and ZIP assets.
 *
 * @group single_content_sync
 */
#[RunTestsInSeparateProcesses]
class ImportFileSecurityTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'single_content_sync'];

  /**
   * Recorded requests to the mock HTTP client.
   *
   * @var array
   */
  protected array $requests = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installConfig(['system', 'file', 'single_content_sync']);
    $private = $this->siteDirectory . '/private';
    mkdir($private);
    $this->setSetting('file_private_path', $private);
    $this->mockResponses(new Response(200, [], 'Safe file contents.'));
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    $container->register('stream_wrapper.private', PrivateStream::class)
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * Sets a mock HTTP client so tests never contact a remote server.
   */
  protected function mockResponses(Response ...$responses): void {
    $handler = HandlerStack::create(new MockHandler($responses));
    $handler->push(Middleware::history($this->requests));
    $this->container->set('http_client', new Client(['handler' => $handler]));
    $this->container->set('single_content_sync.import_file_manager', new ImportFileManager(
      $this->container->get('config.factory'),
      $this->container->get('file_system'),
      $this->container->get('stream_wrapper_manager'),
      $this->container->get('http_client'),
    ));
  }

  /**
   * Gets the file processor as normal imports do.
   */
  protected function mapFile(array $values): array {
    $plugin = $this->container->get('plugin.manager.single_content_sync_base_fields_processor')->createInstance('file');
    return $plugin->mapBaseFieldsValues($values, File::create());
  }

  /**
   * Rejects the reported PHP payload before downloading or writing it.
   */
  public function testReportedPayload(): void {
    try {
      $this->mapFile([
        'uri' => 'public://2026-07/drupal_0.php',
        'url' => 'http://malicious.example/test.php.old',
        'mimetype' => 'image/jpeg',
      ]);
      $this->fail('The executable destination should be rejected.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('unsafe extension', $exception->getMessage());
    }
    $this->assertCount(0, $this->requests);
    $this->assertFileDoesNotExist('public://2026-07/drupal_0.php');
    $this->assertDirectoryDoesNotExist('public://2026-07');
  }

  /**
   * Rejects unsafe destinations even if the source host is trusted.
   */
  public function testUnsafeDestinations(): void {
    $this->config('single_content_sync.settings')->set('trusted_file_hosts', ['source.example'])->save();
    $uris = [
      'public://shell.PHP',
      'public://shell.php.jpg',
      'public://shell.php5.jpg',
      'public://shell.phtml',
      'public://shell.phar',
      'public://shell.js',
      'public://.htaccess',
      'public://.user.ini',
      'public://../escape.txt',
      'public://folder/../../escape.txt',
      'public://folder\\escape.txt',
      'public://%2e%2e/escape.txt',
      'public://folder/.hidden/test.txt',
      'public://test.txt.',
      'public://test.txt ',
      'public://test.txt' . "\0" . '.php',
      'public:///test.txt',
      'temporary://test.txt',
      'file:///tmp/test.txt',
      '/tmp/test.txt',
      'public://test.html',
    ];
    foreach ($uris as $uri) {
      try {
        $this->mapFile(['uri' => $uri, 'url' => 'https://source.example/file']);
        $this->fail('The unsafe destination should be rejected: ' . $uri);
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertNotEmpty($exception->getMessage());
      }
    }
    $this->assertCount(0, $this->requests);
  }

  /**
   * No configured hosts means no remote file requests, including on upgrades.
   */
  public function testRemoteDownloadsDisabledByDefault(): void {
    $this->config('single_content_sync.settings')->clear('trusted_file_hosts')->save();
    try {
      $this->mapFile(['uri' => 'public://test.txt', 'url' => 'https://source.example/file']);
      $this->fail('Remote downloads should be disabled by default.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('not trusted', $exception->getMessage());
    }
    $this->assertCount(0, $this->requests);
    $this->assertFileDoesNotExist('public://test.txt');
  }

  /**
   * Rejects local protocols, credentials and hostname allowlist bypasses.
   */
  public function testUnsafeUrls(): void {
    $this->config('single_content_sync.settings')->set('trusted_file_hosts', ['source.example'])->save();
    $urls = [
      'file:///etc/passwd',
      'php://filter/resource=/etc/passwd',
      'data:text/plain,hello',
      'ftp://source.example/test.txt',
      'https://source.example.attacker.example/file',
      'https://sub.source.example/file',
      'https://source.example@attacker.example/file',
      'https://user:password@source.example/file',
      'https://source.example:8080/file',
      'http://127.0.0.1/file',
      'http://169.254.169.254/file',
      'https://source.example/file#fragment',
      '//source.example/file',
    ];
    foreach ($urls as $url) {
      try {
        $this->mapFile(['uri' => 'public://test.txt', 'url' => $url]);
        $this->fail('The unsafe URL should be rejected: ' . $url);
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertNotEmpty($exception->getMessage());
      }
    }
    $this->assertCount(0, $this->requests);
  }

  /**
   * Valid downloads use a trusted exact host and derive stored metadata.
   */
  public function testTrustedDownload(): void {
    $this->config('single_content_sync.settings')->set('trusted_file_hosts', ['source.example'])->save();
    $values = $this->mapFile([
      'uri' => 'public://2026-07/import.txt',
      'url' => 'https://SOURCE.example/remote-name',
      'name' => 'shell.php',
      'mimetype' => 'text/html',
    ]);
    $this->assertSame('import.txt', $values['filename']);
    $this->assertSame('text/plain', $values['filemime']);
    $this->assertSame('Safe file contents.', file_get_contents($values['uri']));
    $this->assertCount(1, $this->requests);
    $this->assertFalse($this->requests[0]['options']['allow_redirects']);
    $this->assertTrue($this->requests[0]['options']['verify']);
    $this->assertSame(30, $this->requests[0]['options']['timeout']);
  }

  /**
   * Existing assets do not trigger downloads or trust YAML MIME metadata.
   */
  public function testExistingAsset(): void {
    file_put_contents('public://existing.txt', 'Existing asset.');
    $values = $this->mapFile([
      'uri' => 'public://existing.txt',
      'url' => 'file:///etc/passwd',
      'mimetype' => 'text/html',
    ]);
    $this->assertSame('text/plain', $values['filemime']);
    $this->assertCount(0, $this->requests);
  }

  /**
   * Redirects and failed downloads never create destination files.
   */
  public function testHttpErrorsAndRedirects(): void {
    $this->config('single_content_sync.settings')->set('trusted_file_hosts', ['source.example'])->save();
    foreach ([302, 404, 500] as $status) {
      $this->mockResponses(new Response($status, ['Location' => 'http://127.0.0.1/secret'], 'Error body.'));
      try {
        $this->mapFile(['uri' => 'public://test.txt', 'url' => 'https://source.example/file']);
        $this->fail('Only HTTP 200 should be accepted.');
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString('HTTP status', $exception->getMessage());
      }
      $this->assertFileDoesNotExist('public://test.txt');
    }
    $this->assertCount(3, $this->requests);
  }

  /**
   * Rejects executable bytes disguised with an allowed destination extension.
   */
  public function testDisguisedPhpContent(): void {
    $this->config('single_content_sync.settings')->set('trusted_file_hosts', ['source.example'])->save();
    $this->mockResponses(new Response(200, ['Content-Type' => 'image/jpeg'], '<?php echo "test";'));
    try {
      $this->mapFile(['uri' => 'public://test.jpg', 'url' => 'https://source.example/file', 'mimetype' => 'image/jpeg']);
      $this->fail('PHP bytes should be rejected.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('unsafe', $exception->getMessage());
    }
    $this->assertFileDoesNotExist('public://test.jpg');
  }

  /**
   * Rejects downloads exceeding the limit before writing any bytes.
   */
  public function testDownloadSizeLimit(): void {
    $this->config('single_content_sync.settings')->set('trusted_file_hosts', ['source.example'])->save();
    $this->mockResponses(new Response(200, [], str_repeat('a', ImportFileManager::MAX_DOWNLOAD_SIZE + 1)));
    try {
      $this->mapFile(['uri' => 'public://large.txt', 'url' => 'https://source.example/file']);
      $this->fail('An oversized download should be rejected.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('50 MiB', $exception->getMessage());
    }
    $this->assertFileDoesNotExist('public://large.txt');
  }

  /**
   * Empty extension settings reject all assets and never allow wildcards.
   */
  public function testConfiguredExtensions(): void {
    $manager = $this->container->get('single_content_sync.import_file_manager');
    foreach (['', '*', 'php txt'] as $extensions) {
      $this->config('single_content_sync.settings')->set('allowed_file_extensions', $extensions)->save();
      try {
        $manager->validateDestination($extensions === 'php txt' ? 'public://test.php' : 'public://test.txt');
        $this->fail('The extension settings must not permit executable files or wildcard bypasses.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertNotEmpty($exception->getMessage());
      }
    }
  }

  /**
   * ZIP assets use the same extension and content checks as remote imports.
   */
  public function testUnsafeZipAssets(): void {
    $importer = $this->container->get('single_content_sync.importer');
    $source = 'temporary://asset.txt';
    file_put_contents($source, 'Safe asset.');
    $paths = [
      'assets/public/test.php',
      'assets/public/test.php.jpg',
      'assets/private/../../escape.txt',
      'assets/temporary/test.txt',
      'assets/public/.htaccess',
      'assets-invalid/test.txt',
    ];
    foreach ($paths as $path) {
      try {
        $importer->importAssets($source, $path);
        $this->fail('The unsafe ZIP asset should be rejected: ' . $path);
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertNotEmpty($exception->getMessage());
      }
      $this->assertFileExists($source);
    }
    file_put_contents($source, '<?php echo "test";');
    try {
      $importer->importAssets($source, 'assets/public/disguised.txt');
      $this->fail('Disguised PHP in a ZIP should be rejected.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('unsafe', $exception->getMessage());
    }
    $this->assertFileDoesNotExist('public://disguised.txt');
  }

  /**
   * Public, private and legacy ZIP asset layouts remain supported.
   */
  public function testValidZipAssets(): void {
    $paths = [
      'assets/public/folder/test.txt' => 'public://folder/test.txt',
      'assets/private/folder/test.txt' => 'private://folder/test.txt',
      'assets/legacy.txt' => 'public://legacy.txt',
    ];
    foreach ($paths as $path => $uri) {
      $source = 'temporary://asset.txt';
      file_put_contents($source, 'Safe ZIP asset.');
      $this->container->get('single_content_sync.importer')->importAssets($source, $path);
      $this->assertSame('Safe ZIP asset.', file_get_contents($uri));
    }
    $this->assertCount(0, $this->requests);
  }

  /**
   * Unconfigured private assets cannot fall back to public storage.
   */
  public function testUnconfiguredPrivateStorage(): void {
    $this->setSetting('file_private_path', '');
    try {
      $this->container->get('single_content_sync.importer')->importAssets('temporary://asset.txt', 'assets/private/test.txt');
      $this->fail('Unconfigured private storage must reject the asset.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('configured local file storage', $exception->getMessage());
    }
    $this->assertFileDoesNotExist('public://private/test.txt');
  }

  /**
   * Unsafe ZIP entries are rejected before extraction starts.
   */
  public function testZipPreflight(): void {
    $entries = [
      'assets/public/test.php',
      'assets/public/../test.txt',
      'assets/public/.htaccess',
      '../escape.yml',
      'test.php',
      'nested/content.yml',
    ];
    foreach ($entries as $entry) {
      $archive_path = tempnam(sys_get_temp_dir(), 'scs-security-');
      unlink($archive_path);
      $archive_path .= '.zip';
      $archive = new \ZipArchive();
      $archive->open($archive_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
      $archive->addFromString('content.yml', 'entity_type: node');
      $archive->addFromString($entry, 'Test payload.');
      $archive->close();
      try {
        $this->container->get('single_content_sync.importer')->importFromZip($archive_path);
        $this->fail('The unsafe ZIP entry should be rejected: ' . $entry);
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertNotEmpty($exception->getMessage());
      }
      finally {
        unlink($archive_path);
      }
    }
    $this->assertFileDoesNotExist('public://test.php');
  }

  /**
   * Existing symlinks cannot redirect destination writes outside file storage.
   */
  public function testSymlinkDestination(): void {
    $root = tempnam(sys_get_temp_dir(), 'scs-symlink-');
    unlink($root);
    mkdir($root);
    mkdir($root . '/files');
    mkdir($root . '/outside');
    symlink($root . '/outside', $root . '/files/linked');
    $this->setSetting('file_public_path', $root . '/files');
    try {
      $this->mapFile(['uri' => 'public://linked/test.txt', 'url' => 'https://source.example/file']);
      $this->fail('Symlink destinations must be rejected before download.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('symbolic links', $exception->getMessage());
      $this->assertCount(0, $this->requests);
      $this->assertFileDoesNotExist($root . '/outside/test.txt');
    }
    finally {
      unlink($root . '/files/linked');
      rmdir($root . '/files');
      rmdir($root . '/outside');
      rmdir($root);
    }
  }

  /**
   * ZIP symlink entries cannot be extracted.
   */
  public function testZipSymlinkPreflight(): void {
    $archive_path = tempnam(sys_get_temp_dir(), 'scs-security-');
    unlink($archive_path);
    $archive_path .= '.zip';
    $archive = new \ZipArchive();
    $archive->open($archive_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $archive->addFromString('assets/public/link.txt', '/etc/passwd');
    $archive->setExternalAttributesName('assets/public/link.txt', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
    $archive->close();
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('symbolic links');
    try {
      $this->container->get('single_content_sync.importer')->importFromZip($archive_path);
    }
    finally {
      unlink($archive_path);
    }
  }

}
