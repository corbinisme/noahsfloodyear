<?php

namespace Drupal\single_content_sync;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\LocalStream;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use GuzzleHttp\ClientInterface;

/**
 * Validates imported files before accessing remote URLs or writing assets.
 */
class ImportFileManager {

  /**
   * Default extensions for sites that have not yet updated their configuration.
   */
  public const DEFAULT_EXTENSIONS = 'jpg jpeg png gif webp avif ico txt csv pdf doc docx xls xlsx ppt pptx odt ods odp mp3 mp4 wav ogg webm zip gz tar tgz';

  /**
   * Maximum size of a remotely downloaded file (50 MiB).
   */
  public const MAX_DOWNLOAD_SIZE = 52428800;

  /**
   * The configuration factory.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * The filesystem service.
   */
  protected FileSystemInterface $fileSystem;

  /**
   * The stream wrapper manager.
   */
  protected StreamWrapperManagerInterface $streamWrapperManager;

  /**
   * The HTTP client.
   */
  protected ClientInterface $httpClient;

  /**
   * Constructs the import file manager.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    FileSystemInterface $file_system,
    StreamWrapperManagerInterface $stream_wrapper_manager,
    ClientInterface $http_client,
  ) {
    $this->configFactory = $config_factory;
    $this->fileSystem = $file_system;
    $this->streamWrapperManager = $stream_wrapper_manager;
    $this->httpClient = $http_client;
  }

  /**
   * Rejects ambiguous paths, traversal, hidden files and control characters.
   *
   * @param string $path
   *   A relative file or directory path.
   *
   * @throws \InvalidArgumentException
   *   If the path is unsafe.
   */
  protected function validatePath(string $path): void {
    if ($path === '' || preg_match('/[\\\\:%\x00-\x1f\x7f]/', $path)) {
      throw new \InvalidArgumentException('The imported file path is invalid.');
    }
    foreach (explode('/', $path) as $part) {
      if ($part === '' || $part[0] === '.' || $part !== rtrim($part, " .")) {
        throw new \InvalidArgumentException('The imported file path is invalid.');
      }
    }
  }

  /**
   * Validates a public or private destination before any file access.
   *
   * @param string $uri
   *   The destination URI.
   *
   * @throws \InvalidArgumentException
   *   If the destination is unsafe or its extension is not allowed.
   */
  public function validateDestination(string $uri): void {
    if (!preg_match('@^(public|private)://(.+)$@D', $uri, $matches) || !$this->streamWrapperManager->isValidScheme($matches[1])) {
      throw new \InvalidArgumentException('Imported files must use a configured public or private file scheme.');
    }
    $this->validatePath($matches[2]);
    $filename = basename($matches[2]);
    // Also reject executable intermediate extensions, such as file.php.jpg.
    // Keep this compatible with Drupal versions preceding the core constant.
    $insecure_regex = defined(FileSystemInterface::class . '::INSECURE_EXTENSION_REGEX')
      ? FileSystemInterface::INSECURE_EXTENSION_REGEX
      : constant('FILE_INSECURE_EXTENSION_REGEX');
    if (preg_match($insecure_regex, $filename) || preg_match('/\.(php\d*|pht|phtml|shtml|shtm|aspx|user\.ini)(\.|$)/i', $filename)) {
      throw new \InvalidArgumentException('The imported file has an unsafe extension.');
    }
    $extensions = $this->configFactory->get('single_content_sync.settings')->get('allowed_file_extensions') ?? self::DEFAULT_EXTENSIONS;
    $allowed = preg_split('/\s+/', strtolower(trim($extensions)), -1, PREG_SPLIT_NO_EMPTY);
    if (!in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), $allowed, TRUE)) {
      throw new \InvalidArgumentException('The imported file extension is not allowed in Single Content Sync settings.');
    }

    // Resolve existing ancestors separately: a stream wrapper may return FALSE
    // for a nonexistent nested directory, hiding a symlink in a parent path.
    $wrapper = $this->streamWrapperManager->getViaScheme($matches[1]);
    if (!$wrapper instanceof LocalStream || !$wrapper->getDirectoryPath()) {
      throw new \InvalidArgumentException('The imported file directory must be configured local file storage.');
    }
    $root = $this->fileSystem->realpath($matches[1] . '://');
    if (!$root || rtrim($root, '/') === '') {
      throw new \InvalidArgumentException('The imported file directory is not configured.');
    }
    $root = rtrim($root, '/');
    $path = $root;
    foreach (explode('/', $matches[2]) as $part) {
      $path .= '/' . $part;
      if (is_link($path)) {
        throw new \InvalidArgumentException('Imported file destinations cannot contain symbolic links.');
      }
    }
  }

  /**
   * Resolves and validates both current and legacy ZIP asset destinations.
   */
  public function getAssetDestination(string $path): string {
    if (strpos($path, 'assets/') !== 0) {
      throw new \InvalidArgumentException('The imported asset must be inside the assets directory.');
    }
    $relative = substr($path, strlen('assets/'));
    $this->validatePath($relative);
    [$scheme] = explode('/', $relative, 2);
    if (in_array($scheme, ['public', 'private'], TRUE) || $this->streamWrapperManager->isValidScheme($scheme)) {
      $destination = $scheme . '://' . substr($relative, strlen($scheme) + 1);
    }
    else {
      $destination = 'public://' . $relative;
    }
    $this->validateDestination($destination);
    return $destination;
  }

  /**
   * Validates ZIP paths before extraction, including directory entries.
   */
  public function validateArchivePath(string $path): void {
    $this->validatePath(rtrim($path, '/'));
    if (substr($path, -1) === '/') {
      if ($path !== 'assets/' && strpos($path, 'assets/') !== 0) {
        throw new \InvalidArgumentException('Unexpected directory in the import archive.');
      }
      return;
    }
    if (strpos($path, 'assets/') === 0) {
      $this->getAssetDestination($path);
    }
    elseif (strpos($path, '/') !== FALSE || pathinfo($path, PATHINFO_EXTENSION) !== 'yml') {
      throw new \InvalidArgumentException('The import archive may only contain root YAML files and file assets.');
    }
  }

  /**
   * Validates a remote URL against administrator-configured exact host names.
   */
  public function validateUrl(string $url): void {
    $parts = parse_url($url);
    $hosts = $this->configFactory->get('single_content_sync.settings')->get('trusted_file_hosts') ?? [];
    $scheme = strtolower($parts['scheme'] ?? '');
    $allowed_schemes = ['http', 'https'];
    if (!filter_var($url, FILTER_VALIDATE_URL) || !$parts || !isset($parts['host']) || !in_array($scheme, $allowed_schemes, TRUE) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || (isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80))) {
      throw new \InvalidArgumentException('The imported file URL must be an HTTP or HTTPS URL without credentials, fragments or a nonstandard port.');
    }
    if (!in_array(strtolower($parts['host']), array_map('strtolower', $hosts), TRUE)) {
      throw new \InvalidArgumentException('The imported file URL host is not trusted. Configure trusted file hosts or import a ZIP containing the assets.');
    }
  }

  /**
   * Detects MIME types from bytes, rejecting executable PHP content.
   */
  protected function detectMimeType(string $data, string $uri): string {
    $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
    $unsafe_types = [
      'text/x-php',
      'application/x-php',
      'application/x-httpd-php',
      'text/html',
      'application/xhtml+xml',
      'text/javascript',
      'application/javascript',
    ];
    if (!$mime || in_array($mime, $unsafe_types, TRUE) || ($mime === 'image/svg+xml' && strtolower(pathinfo($uri, PATHINFO_EXTENSION)) !== 'svg')) {
      throw new \InvalidArgumentException('The imported file contains an unsafe or unrecognized content type.');
    }
    return $mime;
  }

  /**
   * Downloads a missing file after validating the URL and destination.
   */
  public function download(string $url, string $uri): void {
    $this->validateDestination($uri);
    $this->validateUrl($url);
    $response = $this->httpClient->request('GET', $url, [
      'allow_redirects' => FALSE,
      'http_errors' => FALSE,
      'connect_timeout' => 10,
      'timeout' => 30,
      'read_timeout' => 30,
      'stream' => TRUE,
    ]);
    $body = $response->getBody();
    try {
      if ($response->getStatusCode() !== 200) {
        throw new \RuntimeException('The imported file could not be downloaded (HTTP status must be 200).');
      }
      $data = '';
      while (!$body->eof()) {
        $data .= $body->read(min(8192, self::MAX_DOWNLOAD_SIZE + 1 - strlen($data)));
        if (strlen($data) > self::MAX_DOWNLOAD_SIZE) {
          throw new \RuntimeException('The imported file exceeds the 50 MiB download limit.');
        }
      }
      $this->detectMimeType($data, $uri);
      $directory = $this->fileSystem->dirname($uri);
      if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
        throw new \RuntimeException('The imported file directory could not be prepared.');
      }
      // Recheck after directory creation and do not overwrite an existing file.
      $this->validateDestination($uri);
      $file_exists = class_exists(FileExists::class) ? FileExists::Error : constant(FileSystemInterface::class . '::EXISTS_ERROR');
      $this->fileSystem->saveData($data, $uri, $file_exists);
    }
    finally {
      $body->close();
    }
  }

  /**
   * Returns a MIME type derived from the stored bytes, not imported metadata.
   */
  public function getMimeType(string $uri): string {
    $handle = fopen($uri, 'rb');
    if (!$handle) {
      throw new \RuntimeException('The imported file could not be read.');
    }
    try {
      // Read a bounded prefix; user-space wrappers cannot be passed to finfo.
      return $this->detectMimeType(fread($handle, 8192), $uri);
    }
    finally {
      fclose($handle);
    }
  }

}
