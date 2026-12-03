<?php

declare(strict_types=1);

namespace Drupal\contentimport;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\node\NodeInterface;

/**
 * Converts CSV rows into node values and saves them.
 *
 * Every row is checked against node access for the current user, and the
 * resulting entity is validated before it is saved. Problems are reported by
 * throwing a ContentImportException, so the caller can skip the row.
 */
class ContentImporter {

  use StringTranslationTrait;

  /**
   * Create new nodes.
   */
  public const MODE_CREATE = 'create';

  /**
   * Update existing nodes identified by the "nodeid" column.
   */
  public const MODE_UPDATE = 'update';

  /**
   * Non-field columns understood by the importer.
   */
  protected const BASE_COLUMNS = ['nodeid', 'title', 'langcode', 'author', 'status', 'path'];

  /**
   * Warnings collected while importing the current row.
   *
   * @var string[]
   */
  protected array $warnings = [];

  /**
   * Constructs a ContentImporter.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager
   *   The entity field manager.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The contentimport logger channel.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param object|null $wktGenerator
   *   The geofield WKT generator, when the Geofield module is installed.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected LanguageManagerInterface $languageManager,
    protected AccountProxyInterface $currentUser,
    protected LoggerChannelInterface $logger,
    protected TimeInterface $time,
    protected ?object $wktGenerator = NULL,
  ) {}

  /**
   * Reads one CSV record from an open file handle.
   *
   * @param resource $handle
   *   The file handle.
   *
   * @return array|false
   *   The record, or FALSE at the end of the file.
   */
  public static function readCsvRow($handle): array|false {
    // Pass every argument explicitly: relying on the default $escape value is
    // deprecated in PHP 8.4.
    return fgetcsv($handle, NULL, ',', '"', '\\');
  }

  /**
   * Returns the configurable fields of a content type, keyed by field name.
   *
   * @param string $bundle
   *   The content type machine name.
   *
   * @return \Drupal\Core\Field\FieldDefinitionInterface[]
   *   The field definitions.
   */
  public function getConfigurableFields(string $bundle): array {
    $fields = [];
    foreach ($this->entityFieldManager->getFieldDefinitions('node', $bundle) as $name => $definition) {
      if (!$definition->getFieldStorageDefinition()->isBaseField()) {
        $fields[$name] = $definition;
      }
    }
    return $fields;
  }

  /**
   * Returns every column name the importer understands for a content type.
   *
   * @param string $bundle
   *   The content type machine name.
   *
   * @return string[]
   *   The column names.
   */
  public function getSupportedColumns(string $bundle): array {
    $columns = self::BASE_COLUMNS;
    $definitions = $this->entityFieldManager->getFieldDefinitions('node', $bundle);
    if (!isset($definitions['path'])) {
      $columns = array_diff($columns, ['path']);
    }
    return array_values(array_merge($columns, array_keys($this->getConfigurableFields($bundle))));
  }

  /**
   * Returns the header row of the sample CSV for a content type.
   *
   * @param string $bundle
   *   The content type machine name.
   * @param string $mode
   *   One of the MODE_* constants.
   *
   * @return string[]
   *   The column names.
   */
  public function getSampleHeader(string $bundle, string $mode): array {
    $header = $mode === self::MODE_UPDATE ? ['nodeid', 'title', 'langcode'] : ['title', 'langcode'];
    return array_merge($header, array_keys($this->getConfigurableFields($bundle)));
  }

  /**
   * Normalizes a CSV header row: trims cells, strips a UTF-8 BOM, lowercases.
   *
   * @param array $header
   *   The raw header row.
   *
   * @return string[]
   *   The normalized column names.
   */
  public function normalizeHeader(array $header): array {
    $normalized = [];
    foreach (array_values($header) as $index => $column) {
      $column = (string) $column;
      if ($index === 0) {
        $column = preg_replace('/^\xEF\xBB\xBF/', '', $column);
      }
      $normalized[] = mb_strtolower(trim($column));
    }
    return $normalized;
  }

  /**
   * Checks a normalized header row.
   *
   * @param string[] $header
   *   The normalized header row.
   * @param string $mode
   *   One of the MODE_* constants.
   *
   * @return string[]
   *   Error messages; empty when the header is usable.
   */
  public function validateHeader(array $header, string $mode): array {
    $errors = [];
    $columns = array_filter($header, static fn (string $column): bool => $column !== '');
    if (!$columns) {
      return [(string) $this->t('The CSV file has no header row.')];
    }
    $duplicates = array_unique(array_diff_assoc($columns, array_unique($columns)));
    if ($duplicates) {
      $errors[] = (string) $this->t('Duplicate columns in the CSV header: @columns.', ['@columns' => implode(', ', $duplicates)]);
    }
    $required = $mode === self::MODE_UPDATE ? 'nodeid' : 'title';
    if (!in_array($required, $columns, TRUE)) {
      $errors[] = (string) $this->t('The CSV header must contain a "@column" column.', ['@column' => $required]);
    }
    return $errors;
  }

  /**
   * Returns header columns that the importer will ignore.
   *
   * @param string[] $header
   *   The normalized header row.
   * @param string $bundle
   *   The content type machine name.
   *
   * @return string[]
   *   The ignored column names.
   */
  public function getIgnoredColumns(array $header, string $bundle): array {
    $columns = array_filter($header, static fn (string $column): bool => $column !== '');
    return array_values(array_diff($columns, $this->getSupportedColumns($bundle)));
  }

  /**
   * Combines a header row and a data row into an associative array.
   *
   * @param string[] $header
   *   The normalized header row.
   * @param array $data
   *   The data row.
   *
   * @return array<string, string>
   *   Cell values keyed by column name.
   */
  public function combineRow(array $header, array $data): array {
    $row = [];
    foreach ($header as $index => $column) {
      if ($column !== '') {
        $row[$column] = isset($data[$index]) ? (string) $data[$index] : '';
      }
    }
    return $row;
  }

  /**
   * Imports one CSV row.
   *
   * @param array<string, string> $row
   *   Cell values keyed by column name.
   * @param string $bundle
   *   The content type machine name.
   * @param string $mode
   *   One of the MODE_* constants.
   * @param array $options
   *   Import options:
   *   - text_format: The text format for formatted text fields.
   *   - create_users: Whether missing users referenced by email may be
   *     created (as blocked accounts).
   *
   * @return array
   *   An array with the keys:
   *   - operation: "created" or "updated".
   *   - nid: The node ID.
   *   - warnings: Non-fatal problems found in the row.
   *
   * @throws \Drupal\contentimport\ContentImportException
   *   When the row cannot be imported.
   */
  public function importRow(array $row, string $bundle, string $mode, array $options = []): array {
    $this->warnings = [];
    $options += ['text_format' => NULL, 'create_users' => FALSE];
    $storage = $this->entityTypeManager->getStorage('node');
    $langcode = $this->resolveLangcode($row['langcode'] ?? '');

    if ($mode === self::MODE_UPDATE) {
      $node = $this->loadNodeForUpdate($row['nodeid'] ?? '', $bundle, $langcode);
    }
    elseif ($mode === self::MODE_CREATE) {
      $access = $this->entityTypeManager->getAccessControlHandler('node')->createAccess($bundle, $this->currentUser);
      if (!$access) {
        throw ContentImportException::fromMarkup($this->t('You are not allowed to create @bundle content.', ['@bundle' => $bundle]));
      }
      if (trim($row['title'] ?? '') === '') {
        throw ContentImportException::fromMarkup($this->t('The title is empty.'));
      }
      /** @var \Drupal\node\NodeInterface $node */
      $node = $storage->create([
        'type' => $bundle,
        'langcode' => $langcode ?? $this->languageManager->getDefaultLanguage()->getId(),
        'uid' => $this->currentUser->id(),
        'promote' => 0,
        'sticky' => 0,
      ]);
    }
    else {
      throw ContentImportException::fromMarkup($this->t('Unknown import type "@mode".', ['@mode' => $mode]));
    }

    $fields = $this->getConfigurableFields($bundle);
    $touched = [];
    foreach ($row as $column => $raw) {
      $value = trim($raw);
      switch ($column) {
        case 'nodeid':
        case 'langcode':
          break;

        case 'title':
          if ($value !== '') {
            $node->setTitle($value);
            $touched[] = 'title';
          }
          break;

        case 'author':
          if ($value !== '') {
            $uid = $this->lookupUserId($value);
            if ($uid !== NULL) {
              $node->setOwnerId($uid);
              $touched[] = 'uid';
            }
            else {
              $this->warn($this->t('Author "@name" does not exist; the author was not changed.', ['@name' => $value]));
            }
          }
          break;

        case 'status':
          if ($value !== '') {
            $node->setPublished($this->toBool($value));
            $touched[] = 'status';
          }
          break;

        case 'path':
          if ($node->hasField('path')) {
            $node->set('path', ['alias' => $value === '' ? '' : '/' . ltrim($value, '/')]);
            $touched[] = 'path';
          }
          break;

        default:
          if (!isset($fields[$column])) {
            break;
          }
          if ($value === '') {
            // An empty cell clears the field when updating.
            if ($mode === self::MODE_UPDATE) {
              $node->set($column, NULL);
              $touched[] = $column;
            }
            break;
          }
          $items = $this->convertValue($fields[$column], $value, $bundle, $options);
          if ($items !== NULL) {
            $node->set($column, $items);
            $touched[] = $column;
          }
      }
    }

    $violations = $node->validate();
    if ($mode === self::MODE_UPDATE) {
      // Only report problems in fields this row changed, so existing invalid
      // data elsewhere on the node does not block the update.
      $violations->filterByFields(array_diff(array_keys($node->getFieldDefinitions()), $touched));
    }
    if ($violations->count() > 0) {
      $messages = [];
      foreach ($violations as $violation) {
        $path = $violation->getPropertyPath();
        $messages[] = ($path !== '' ? $path . ': ' : '') . strip_tags((string) $violation->getMessage());
      }
      throw new ContentImportException(implode(' ', $messages));
    }

    $node->save();

    return [
      'operation' => $mode === self::MODE_UPDATE ? 'updated' : 'created',
      'nid' => (int) $node->id(),
      'warnings' => $this->warnings,
    ];
  }

  /**
   * Loads and checks the node to update.
   *
   * @param string $nid
   *   The value of the "nodeid" column.
   * @param string $bundle
   *   The content type the user selected.
   * @param string|null $langcode
   *   The language of the row, or NULL to keep the node's language.
   *
   * @return \Drupal\node\NodeInterface
   *   The node (or translation) to update.
   *
   * @throws \Drupal\contentimport\ContentImportException
   */
  protected function loadNodeForUpdate(string $nid, string $bundle, ?string $langcode): NodeInterface {
    $nid = trim($nid);
    if (!ctype_digit($nid)) {
      throw ContentImportException::fromMarkup($this->t('The nodeid "@nid" is missing or not a number.', ['@nid' => $nid]));
    }
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface) {
      throw ContentImportException::fromMarkup($this->t('Node @nid does not exist.', ['@nid' => $nid]));
    }
    if ($node->bundle() !== $bundle) {
      throw ContentImportException::fromMarkup($this->t('Node @nid is not of type @bundle.', [
        '@nid' => $nid,
        '@bundle' => $bundle,
      ]));
    }

    if ($langcode !== NULL && $langcode !== $node->language()->getId()) {
      if ($node->hasTranslation($langcode)) {
        $node = $node->getTranslation($langcode);
      }
      elseif ($node->isTranslatable()) {
        $node = $node->addTranslation($langcode);
      }
      else {
        throw ContentImportException::fromMarkup($this->t('Node @nid cannot be translated into "@langcode".', [
          '@nid' => $nid,
          '@langcode' => $langcode,
        ]));
      }
    }

    if (!$node->access('update', $this->currentUser)) {
      throw ContentImportException::fromMarkup($this->t('You are not allowed to update node @nid.', ['@nid' => $nid]));
    }

    $node_type = $this->entityTypeManager->getStorage('node_type')->load($bundle);
    if ($node_type && $node_type->shouldCreateNewRevision()) {
      $node->setNewRevision(TRUE);
      $node->setRevisionUserId((int) $this->currentUser->id());
      $node->setRevisionCreationTime($this->time->getRequestTime());
      $node->setRevisionLogMessage('Updated by Content Import.');
    }
    return $node;
  }

  /**
   * Converts a non-empty cell into field items for a configurable field.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $definition
   *   The field definition.
   * @param string $value
   *   The trimmed, non-empty cell value.
   * @param string $bundle
   *   The content type machine name.
   * @param array $options
   *   The import options.
   *
   * @return mixed
   *   The field value, or NULL to leave the field unchanged.
   *
   * @throws \Drupal\contentimport\ContentImportException
   */
  protected function convertValue(FieldDefinitionInterface $definition, string $value, string $bundle, array $options): mixed {
    switch ($definition->getType()) {
      case 'text':
      case 'text_long':
      case 'text_with_summary':
        return ['value' => $value, 'format' => $this->resolveTextFormat($definition, $options['text_format'])];

      case 'boolean':
        return (int) $this->toBool($value);

      case 'list_string':
      case 'list_integer':
      case 'list_float':
        return $this->splitList($value, ',');

      case 'datetime':
        return $this->convertDate($definition, $value);

      case 'timestamp':
        if (ctype_digit($value)) {
          return (int) $value;
        }
        $timestamp = strtotime($value);
        if ($timestamp === FALSE) {
          throw ContentImportException::fromMarkup($this->t('"@value" is not a valid date for @field.', [
            '@value' => $value,
            '@field' => $definition->getName(),
          ]));
        }
        return $timestamp;

      case 'image':
        return $this->convertImage($value, $bundle);

      case 'entity_reference':
        return $this->convertEntityReference($definition, $value, (bool) $options['create_users']);

      case 'entity_reference_revisions':
        $this->warn($this->t('Field @field (paragraphs/revisions) cannot be imported from CSV and was skipped.', ['@field' => $definition->getName()]));
        return NULL;

      case 'geolocation':
        return array_map(
          static fn (array $point): array => ['lat' => $point[0], 'lng' => $point[1]],
          $this->parseCoordinates($value, $definition->getName()),
        );

      case 'geofield':
        if ($this->wktGenerator === NULL) {
          $this->warn($this->t('Field @field was skipped because the Geofield WKT generator is not available.', ['@field' => $definition->getName()]));
          return NULL;
        }
        $points = [];
        foreach ($this->parseCoordinates($value, $definition->getName()) as [$lat, $lng]) {
          $points[] = $this->wktGenerator->wktBuildPoint([$lng, $lat]);
        }
        return $points;

      default:
        return $value;
    }
  }

  /**
   * Picks a text format the field allows and the current user may use.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $definition
   *   The text field definition.
   * @param string|null $requested
   *   The format chosen on the import form.
   *
   * @return string
   *   The text format ID.
   *
   * @throws \Drupal\contentimport\ContentImportException
   */
  protected function resolveTextFormat(FieldDefinitionInterface $definition, ?string $requested): string {
    $usable = $this->getUsableFormats();
    $format = $requested ?? array_key_first($usable);
    if ($format === NULL || !isset($usable[$format])) {
      throw ContentImportException::fromMarkup($this->t('You are not allowed to use the text format "@format".', ['@format' => (string) $format]));
    }

    $allowed = array_values(array_filter((array) ($definition->getSetting('allowed_formats') ?? [])));
    if ($allowed && !in_array($format, $allowed, TRUE)) {
      foreach ($allowed as $candidate) {
        if (isset($usable[$candidate])) {
          $this->warn($this->t('Field @field does not allow "@format"; used "@used" instead.', [
            '@field' => $definition->getName(),
            '@format' => $format,
            '@used' => $candidate,
          ]));
          return $candidate;
        }
      }
      throw ContentImportException::fromMarkup($this->t('None of the text formats allowed in @field are available to you.', ['@field' => $definition->getName()]));
    }
    return $format;
  }

  /**
   * Returns the enabled text formats the current user may use, by weight.
   *
   * This replaces filter_formats() and filter_default_format(), which are
   * deprecated in Drupal 11.4 while their replacement service does not exist
   * in Drupal 10.3. The first format returned is the user's default format.
   *
   * @return array<string, string>
   *   Text format labels keyed by format ID.
   */
  public function getUsableFormats(): array {
    /** @var \Drupal\filter\FilterFormatInterface[] $formats */
    $formats = $this->entityTypeManager->getStorage('filter_format')->loadByProperties(['status' => TRUE]);
    uasort($formats, static fn ($a, $b): int => $a->get('weight') <=> $b->get('weight'));
    $usable = [];
    foreach ($formats as $id => $format) {
      if ($format->access('use', $this->currentUser)) {
        $usable[$id] = (string) $format->label();
      }
    }
    return $usable;
  }

  /**
   * Converts a date string for a datetime field.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $definition
   *   The datetime field definition.
   * @param string $value
   *   The cell value.
   *
   * @return array
   *   The field item value in storage format.
   *
   * @throws \Drupal\contentimport\ContentImportException
   */
  protected function convertDate(FieldDefinitionInterface $definition, string $value): array {
    $date_only = $definition->getSetting('datetime_type') === 'date';
    // Date-only values have no time zone; date and time values are read in the
    // importing user's time zone and stored in UTC, as core expects.
    $date = new DrupalDateTime($value, $date_only ? 'UTC' : $this->currentUser->getTimeZone());
    if ($date->hasErrors()) {
      throw ContentImportException::fromMarkup($this->t('"@value" is not a valid date for @field.', [
        '@value' => $value,
        '@field' => $definition->getName(),
      ]));
    }
    if ($date_only) {
      return ['value' => $date->format('Y-m-d')];
    }
    $date->setTimezone(new \DateTimeZone('UTC'));
    return ['value' => $date->format('Y-m-d\TH:i:s')];
  }

  /**
   * Finds or registers an image placed in public://{bundle}/images/.
   *
   * @param string $value
   *   The image file name from the CSV.
   * @param string $bundle
   *   The content type machine name (validated by the form).
   *
   * @return array|null
   *   The image item, or NULL when the file is missing.
   *
   * @throws \Drupal\contentimport\ContentImportException
   */
  protected function convertImage(string $value, string $bundle): ?array {
    $name = basename(str_replace('\\', '/', $value));
    // Plain file names only: no directories, wildcards or hidden files.
    if ($name !== $value || $name === '' || str_starts_with($name, '.') || preg_match('/[*?\[\]{}\x00-\x1F]/', $name)) {
      throw ContentImportException::fromMarkup($this->t('"@value" is not a valid image file name. Use the file name only.', ['@value' => $value]));
    }

    $uri = 'public://' . $bundle . '/images/' . $name;
    if (!file_exists($uri)) {
      $this->warn($this->t('Image @uri was not found and was skipped.', ['@uri' => $uri]));
      return NULL;
    }

    $storage = $this->entityTypeManager->getStorage('file');
    $files = $storage->loadByProperties(['uri' => $uri]);
    /** @var \Drupal\file\FileInterface|false $file */
    $file = reset($files);
    if (!$file) {
      /** @var \Drupal\file\FileInterface $file */
      $file = $storage->create([
        'uri' => $uri,
        'uid' => $this->currentUser->id(),
      ]);
      $file->setPermanent();
      $file->save();
    }

    $label = pathinfo($name, PATHINFO_FILENAME);
    return ['target_id' => $file->id(), 'alt' => $label, 'title' => $label];
  }

  /**
   * Converts a cell into entity reference items.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $definition
   *   The entity reference field definition.
   * @param string $value
   *   The cell value.
   * @param bool $create_users
   *   Whether missing users may be created.
   *
   * @return array|null
   *   The reference items, or NULL when nothing could be resolved.
   *
   * @throws \Drupal\contentimport\ContentImportException
   */
  protected function convertEntityReference(FieldDefinitionInterface $definition, string $value, bool $create_users): ?array {
    $target_type = $definition->getSetting('target_type');
    $handler_settings = $definition->getSetting('handler_settings') ?: [];
    $target_bundles = $handler_settings['target_bundles'] ?? NULL;

    $ids = match ($target_type) {
      'taxonomy_term' => $this->resolveTerms($value, $target_bundles, $definition->getName()),
      'user' => $this->resolveUsers($value, $create_users),
      'node' => $this->resolveNodes($value, $target_bundles),
      default => $this->resolveIds($target_type, $value),
    };
    return $ids ? array_map(static fn ($id): array => ['target_id' => $id], $ids) : NULL;
  }

  /**
   * Resolves term names, creating missing terms in an allowed vocabulary.
   *
   * With a single target vocabulary the cell is "term1, term2"; otherwise it
   * is "vocabulary:term1, term2" and the vocabulary must be one of the field's
   * targets. Vocabularies are never created.
   *
   * @param string $value
   *   The cell value.
   * @param array|null $target_bundles
   *   The field's target vocabularies, or NULL for all.
   * @param string $field_name
   *   The field name, for messages.
   *
   * @return int[]
   *   Term IDs.
   *
   * @throws \Drupal\contentimport\ContentImportException
   */
  protected function resolveTerms(string $value, ?array $target_bundles, string $field_name): array {
    if (!$this->entityTypeManager->hasDefinition('taxonomy_term')) {
      return [];
    }
    if (is_array($target_bundles) && count($target_bundles) === 1) {
      $vid = (string) reset($target_bundles);
      $names = $value;
    }
    else {
      if (!str_contains($value, ':')) {
        throw ContentImportException::fromMarkup($this->t('Field @field references several vocabularies; use "vocabulary:term1,term2".', ['@field' => $field_name]));
      }
      [$vocabulary, $names] = array_map('trim', explode(':', $value, 2));
      $vid = $this->resolveVocabularyId($vocabulary, $target_bundles);
      if ($vid === NULL) {
        throw ContentImportException::fromMarkup($this->t('Vocabulary "@vocabulary" does not exist or is not allowed in @field.', [
          '@vocabulary' => $vocabulary,
          '@field' => $field_name,
        ]));
      }
    }

    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $can_create = $this->entityTypeManager->getAccessControlHandler('taxonomy_term')->createAccess($vid, $this->currentUser);
    $ids = [];
    foreach (array_unique($this->splitList($names, ',')) as $name) {
      $terms = $storage->loadByProperties(['vid' => $vid, 'name' => $name]);
      $term = reset($terms);
      if (!$term) {
        if (!$can_create) {
          $this->warn($this->t('Term "@term" does not exist in @vid and you may not create it.', [
            '@term' => $name,
            '@vid' => $vid,
          ]));
          continue;
        }
        $term = $storage->create(['vid' => $vid, 'name' => $name]);
        $term->save();
      }
      $ids[] = (int) $term->id();
    }
    return $ids;
  }

  /**
   * Finds a vocabulary by machine name or label within the allowed targets.
   *
   * @param string $vocabulary
   *   The vocabulary machine name or label from the CSV.
   * @param array|null $target_bundles
   *   The field's target vocabularies, or NULL for all.
   *
   * @return string|null
   *   The vocabulary ID, or NULL if not found or not allowed.
   */
  protected function resolveVocabularyId(string $vocabulary, ?array $target_bundles): ?string {
    if ($vocabulary === '') {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('taxonomy_vocabulary');
    $candidates = array_unique([
      $vocabulary,
      preg_replace('@[^a-z0-9_]+@', '_', mb_strtolower($vocabulary)),
    ]);
    $found = NULL;
    foreach ($candidates as $candidate) {
      if ($storage->load($candidate)) {
        $found = $candidate;
        break;
      }
    }
    if ($found === NULL) {
      $by_label = $storage->loadByProperties(['name' => $vocabulary]);
      $found = $by_label ? (string) key($by_label) : NULL;
    }
    if ($found !== NULL && is_array($target_bundles) && $target_bundles && !in_array($found, $target_bundles, TRUE)) {
      return NULL;
    }
    return $found;
  }

  /**
   * Resolves users by email address or username.
   *
   * @param string $value
   *   Comma-separated emails or usernames.
   * @param bool $create_users
   *   Whether to create missing users (blocked) from email addresses. This
   *   also requires the "administer users" permission.
   *
   * @return int[]
   *   User IDs.
   */
  protected function resolveUsers(string $value, bool $create_users): array {
    $storage = $this->entityTypeManager->getStorage('user');
    $can_create = $create_users && $this->currentUser->hasPermission('administer users');
    $ids = [];
    foreach ($this->splitList($value, ',') as $identifier) {
      $is_email = (bool) filter_var($identifier, FILTER_VALIDATE_EMAIL);
      $users = $storage->loadByProperties([$is_email ? 'mail' : 'name' => $identifier]);
      $user = reset($users);
      if (!$user && $can_create && $is_email) {
        $user = $storage->create([
          'name' => $identifier,
          'mail' => $identifier,
          'init' => $identifier,
          'status' => 0,
        ]);
        $violations = $user->validate();
        if ($violations->count() > 0) {
          $this->warn($this->t('User "@user" could not be created: @message', [
            '@user' => $identifier,
            '@message' => strip_tags((string) $violations->get(0)->getMessage()),
          ]));
          continue;
        }
        $user->save();
        $this->logger->notice('Created blocked user @name while importing content.', ['@name' => $identifier]);
      }
      if (!$user) {
        $this->warn($this->t('User "@user" does not exist and was skipped.', ['@user' => $identifier]));
        continue;
      }
      $ids[] = (int) $user->id();
    }
    return $ids;
  }

  /**
   * Resolves node titles (colon-separated) the current user can view.
   *
   * @param string $value
   *   Colon-separated node titles.
   * @param array|null $target_bundles
   *   The field's target content types, or NULL for all.
   *
   * @return int[]
   *   Node IDs.
   */
  protected function resolveNodes(string $value, ?array $target_bundles): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = [];
    foreach ($this->splitList($value, ':') as $title) {
      $query = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('title', $title)
        ->sort('nid')
        ->range(0, 1);
      if (is_array($target_bundles) && $target_bundles) {
        $query->condition('type', array_values($target_bundles), 'IN');
      }
      $result = $query->execute();
      if (!$result) {
        $this->warn($this->t('Content "@title" was not found and was skipped.', ['@title' => $title]));
        continue;
      }
      $ids[] = (int) reset($result);
    }
    return $ids;
  }

  /**
   * Resolves numeric IDs for other entity types.
   *
   * @param string $target_type
   *   The target entity type ID.
   * @param string $value
   *   Comma-separated entity IDs.
   *
   * @return array
   *   IDs of entities that exist and the current user can view.
   */
  protected function resolveIds(string $target_type, string $value): array {
    if (!$this->entityTypeManager->hasDefinition($target_type)) {
      return [];
    }
    $ids = [];
    $entities = $this->entityTypeManager->getStorage($target_type)->loadMultiple($this->splitList($value, ','));
    foreach ($entities as $id => $entity) {
      if ($entity->access('view', $this->currentUser)) {
        $ids[] = $id;
      }
    }
    if (count($ids) !== count($this->splitList($value, ','))) {
      $this->warn($this->t('Some @type references in "@value" were not found or not accessible.', [
        '@type' => $target_type,
        '@value' => $value,
      ]));
    }
    return $ids;
  }

  /**
   * Parses "lat,lng;lat,lng" into coordinate pairs.
   *
   * @param string $value
   *   The cell value.
   * @param string $field_name
   *   The field name, for messages.
   *
   * @return array<int, array{0: float, 1: float}>
   *   Latitude/longitude pairs.
   *
   * @throws \Drupal\contentimport\ContentImportException
   */
  protected function parseCoordinates(string $value, string $field_name): array {
    $points = [];
    foreach ($this->splitList($value, ';') as $pair) {
      $parts = array_map('trim', explode(',', $pair));
      if (count($parts) !== 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
        throw ContentImportException::fromMarkup($this->t('"@pair" is not a valid "latitude,longitude" pair for @field.', [
          '@pair' => $pair,
          '@field' => $field_name,
        ]));
      }
      $points[] = [(float) $parts[0], (float) $parts[1]];
    }
    return $points;
  }

  /**
   * Validates a language code.
   *
   * @param string $value
   *   The cell value.
   *
   * @return string|null
   *   The language code, or NULL when the cell is empty.
   *
   * @throws \Drupal\contentimport\ContentImportException
   */
  protected function resolveLangcode(string $value): ?string {
    $value = trim($value);
    if ($value === '') {
      return NULL;
    }
    if (!$this->languageManager->getLanguage($value)) {
      throw ContentImportException::fromMarkup($this->t('The language "@langcode" is not enabled on this site.', ['@langcode' => $value]));
    }
    return $value;
  }

  /**
   * Finds a user ID by username.
   *
   * @param string $name
   *   The username.
   *
   * @return int|null
   *   The user ID, or NULL when not found.
   */
  protected function lookupUserId(string $name): ?int {
    $users = $this->entityTypeManager->getStorage('user')->loadByProperties(['name' => $name]);
    $user = reset($users);
    return $user ? (int) $user->id() : NULL;
  }

  /**
   * Interprets yes/no style cell values.
   *
   * @param string $value
   *   The cell value.
   *
   * @return bool
   *   TRUE for on, yes, true or 1.
   */
  protected function toBool(string $value): bool {
    return in_array(mb_strtolower(trim($value)), ['1', 'on', 'yes', 'true'], TRUE);
  }

  /**
   * Splits a cell on a delimiter, trimming and dropping empty parts.
   *
   * @param string $value
   *   The cell value.
   * @param string $delimiter
   *   The delimiter.
   *
   * @return string[]
   *   The parts.
   */
  protected function splitList(string $value, string $delimiter): array {
    $parts = array_map('trim', explode($delimiter, $value));
    return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
  }

  /**
   * Records a warning for the current row.
   *
   * @param \Stringable|string $message
   *   The message.
   */
  protected function warn(\Stringable|string $message): void {
    $this->warnings[] = (string) $message;
  }

}
