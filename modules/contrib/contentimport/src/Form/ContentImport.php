<?php

declare(strict_types=1);

namespace Drupal\contentimport\Form;

use Drupal\contentimport\ContentImportBatch;
use Drupal\contentimport\ContentImporter;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Uploads a CSV file and imports its rows as nodes.
 */
class ContentImport extends FormBase {

  /**
   * Constructs the form.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\contentimport\ContentImporter $importer
   *   The content importer.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system service.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ContentImporter $importer,
    protected FileSystemInterface $fileSystem,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('contentimport.importer'),
      $container->get('file_system'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'contentimport';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'contentimport/common-styling';

    $content_types = $this->getContentTypeOptions();
    $ajax = [
      'callback' => '::refreshSample',
      'wrapper' => 'contentimport-sample',
      'event' => 'change',
    ];

    $form['contentimport_contenttype'] = [
      '#type' => 'select',
      '#title' => $this->t('Content type'),
      '#options' => $content_types,
      '#empty_option' => $this->t('- Select -'),
      '#required' => TRUE,
      '#description' => $this->t('The content type to create or update.'),
      '#ajax' => $ajax,
      '#limit_validation_errors' => [['contentimport_contenttype'], ['contentimport_importtype']],
    ];

    $form['contentimport_importtype'] = [
      '#type' => 'select',
      '#title' => $this->t('Import type'),
      '#options' => [
        ContentImporter::MODE_CREATE => $this->t('Create new content'),
        ContentImporter::MODE_UPDATE => $this->t('Update existing content (requires a "nodeid" column)'),
      ],
      '#default_value' => ContentImporter::MODE_CREATE,
      '#required' => TRUE,
      '#ajax' => $ajax,
      '#limit_validation_errors' => [['contentimport_contenttype'], ['contentimport_importtype']],
    ];

    $form['sample'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'contentimport-sample',
        'class' => ['contentimport-sample'],
      ],
    ];
    $bundle = (string) $form_state->getValue('contentimport_contenttype', '');
    $mode = (string) $form_state->getValue('contentimport_importtype', ContentImporter::MODE_CREATE);
    if (isset($content_types[$bundle]) && in_array($mode, [ContentImporter::MODE_CREATE, ContentImporter::MODE_UPDATE], TRUE)) {
      $form['sample']['link'] = [
        '#type' => 'link',
        '#title' => $this->t('Download sample CSV'),
        '#url' => Url::fromRoute('contentimport.sample', ['node_type' => $bundle, 'mode' => $mode]),
        '#attributes' => ['class' => ['button', 'button--small']],
      ];
    }

    $formats = $this->importer->getUsableFormats();
    $form['text_format'] = [
      '#type' => 'select',
      '#title' => $this->t('Text format'),
      '#options' => $formats,
      '#default_value' => isset($formats['full_html']) ? 'full_html' : array_key_first($formats),
      '#description' => $this->t('Used for formatted text fields. Only formats you are allowed to use are listed; fields that restrict formats use their first allowed format instead.'),
      '#access' => count($formats) > 0,
    ];

    $form['create_users'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Create missing users referenced by email'),
      '#description' => $this->t('Users referenced in user reference fields that do not exist are created as <strong>blocked</strong> accounts. Otherwise they are skipped.'),
      '#default_value' => FALSE,
      '#access' => $this->currentUser()->hasPermission('administer users'),
    ];

    $upload_location = 'temporary://contentimport';
    if (!$this->fileSystem->prepareDirectory($upload_location, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      $form['upload_unavailable'] = [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => ['class' => ['messages', 'messages--error'], 'role' => 'alert'],
        '#value' => $this->t('The temporary directory %path does not exist or is not writable, so CSV files cannot be uploaded. Check the "file_temp_path" setting in settings.php or the <a href=":url">File system settings</a>.', [
          '%path' => $this->fileSystem->getTempDirectory(),
          ':url' => Url::fromRoute('system.file_system_settings')->toString(),
        ]),
        '#weight' => -100,
      ];
    }

    $form['csv_file'] = [
      '#type' => 'managed_file',
      // Core's upload error logging reads #field_name; without it a failed
      // upload ends in a TypeError instead of a form error.
      '#field_name' => 'csv_file',
      '#title' => $this->t('CSV file'),
      '#required' => TRUE,
      '#upload_location' => $upload_location,
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'csv'],
      ],
      '#description' => $this->t('Comma-separated, UTF-8. The first row must contain field machine names. Images must already be uploaded to public://&lt;content type&gt;/images/.'),
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Import'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * AJAX callback: refreshes the sample CSV link.
   */
  public function refreshSample(array &$form, FormStateInterface $form_state): array {
    return $form['sample'];
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    if (($trigger['#array_parents'] ?? []) !== ['actions', 'submit']) {
      return;
    }

    $bundle = (string) $form_state->getValue('contentimport_contenttype');
    $mode = (string) $form_state->getValue('contentimport_importtype');
    if (!isset($this->getContentTypeOptions()[$bundle])) {
      $form_state->setErrorByName('contentimport_contenttype', $this->t('Select a valid content type.'));
      return;
    }
    if ($mode === ContentImporter::MODE_CREATE
      && !$this->entityTypeManager->getAccessControlHandler('node')->createAccess($bundle)) {
      $form_state->setErrorByName('contentimport_contenttype', $this->t('You are not allowed to create content of this type.'));
      return;
    }

    $format = $form_state->getValue('text_format');
    if ($format !== NULL && !array_key_exists($format, $this->importer->getUsableFormats())) {
      $form_state->setErrorByName('text_format', $this->t('Select a text format you are allowed to use.'));
    }

    $file = $this->getUploadedFile($form_state);
    if (!$file) {
      return;
    }
    $handle = @fopen($file->getFileUri(), 'r');
    if (!$handle) {
      $form_state->setErrorByName('csv_file', $this->t('The uploaded file could not be read.'));
      return;
    }
    $header = $this->importer->normalizeHeader(ContentImporter::readCsvRow($handle) ?: []);
    fclose($handle);

    $errors = $this->importer->validateHeader($header, $mode);
    if ($errors) {
      $form_state->setErrorByName('csv_file', implode(' ', $errors));
      return;
    }
    $form_state->set('ignored_columns', $this->importer->getIgnoredColumns($header, $bundle));
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $file = $this->getUploadedFile($form_state);
    if (!$file) {
      return;
    }

    if ($ignored = $form_state->get('ignored_columns')) {
      $this->messenger()->addWarning($this->t('These columns do not match a field and were ignored: @columns.', [
        '@columns' => implode(', ', $ignored),
      ]));
    }

    $options = [
      'text_format' => $form_state->getValue('text_format'),
      'create_users' => (bool) $form_state->getValue('create_users'),
    ];

    $batch = (new BatchBuilder())
      ->setTitle($this->t('Importing content'))
      ->setInitMessage($this->t('Reading the CSV file...'))
      ->setProgressMessage('')
      ->setErrorMessage($this->t('The import hit an error. Check the site log for details.'))
      ->addOperation([ContentImportBatch::class, 'process'], [
        (int) $file->id(),
        (string) $form_state->getValue('contentimport_contenttype'),
        (string) $form_state->getValue('contentimport_importtype'),
        $options,
      ])
      ->setFinishCallback([ContentImportBatch::class, 'finished']);

    batch_set($batch->toArray());
  }

  /**
   * Returns content types as select options.
   *
   * @return array<string, string>
   *   Content type labels keyed by machine name.
   */
  protected function getContentTypeOptions(): array {
    $options = [];
    foreach ($this->entityTypeManager->getStorage('node_type')->loadMultiple() as $id => $type) {
      $options[$id] = $type->label();
    }
    asort($options, SORT_NATURAL | SORT_FLAG_CASE);
    return $options;
  }

  /**
   * Loads the uploaded CSV file entity.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file, or NULL if none was uploaded.
   */
  protected function getUploadedFile(FormStateInterface $form_state) {
    $fids = (array) $form_state->getValue('csv_file', []);
    $fid = reset($fids);
    if (!$fid) {
      return NULL;
    }
    /** @var \Drupal\file\FileInterface|null $file */
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    return $file;
  }

}
