<?php

namespace Drupal\media_drop\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Url;
use Drupal\media_drop\Service\DepotCleanupService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Depot deletion confirmation form.
 */
class DepotDeleteForm extends ConfirmFormBase {

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The depot to delete.
   *
   * @var object
   */
  protected $depot;

  /**
   * The depot cleanup service.
   *
   * @var \Drupal\media_drop\Service\DepotCleanupService
   */
  protected $cleanupService;

  /**
   * Constructs a new DepotDeleteForm.
   */
  public function __construct(Connection $database, DepotCleanupService $cleanup_service) {
    $this->database = $database;
    $this->cleanupService = $cleanup_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('database'),
      $container->get('media_drop.depot_cleanup')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_drop_depot_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, $depot_id = NULL) {
    $this->depot = $this->database->select('media_drop_depots', 'a')
      ->fields('a')
      ->condition('id', $depot_id)
      ->execute()
      ->fetchObject();

    if (!$this->depot) {
      $this->messenger()->addError($this->t('Depot not found.'));
      $form_state->setRedirect('media_drop.depot_list');
      return [];
    }

    // Count associated uploads.
    $upload_count = $this->database->select('media_drop_uploads', 'u')
      ->condition('depot_id', $this->depot->id)
      ->countQuery()
      ->execute()
      ->fetchField();

    if ($upload_count > 0) {
      $form['warning'] = [
        '#markup' => '<div class="messages messages--warning">' .
        $this->t('Warning: this depot contains @count media item(s). By default the media are kept and only their links with this depot are removed. You can choose to delete them below.', [
          '@count' => $upload_count,
        ]) .
        '</div>',
      ];
    }

    // Inspect the physical depot directory so the administrator knows what
    // will happen to the directory tree.
    $scan = $this->cleanupService->scanDepot($this->depot);
    if ($scan['exists']) {
      if ($scan['files'] > 0) {
        $form['directory_warning'] = [
          '#markup' => '<div class="messages messages--warning">' .
          $this->t('The depot directory still contains @count file(s) (@size). By default files are kept. Empty folders can be removed, and folders that still contain files are kept unless you choose to delete files below.', [
            '@count' => $scan['files'],
            '@size' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create($scan['bytes']), fn() => format_size($scan['bytes'])),
          ]) .
          '</div>',
        ];
      }
      else {
        $form['directory_warning'] = [
          '#markup' => '<div class="messages messages--status">' .
          $this->t('The depot directory contains no files. Its empty folders can be removed safely.') .
          '</div>',
        ];
      }
    }

    $form['delete_empty_directories'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Delete empty folders belonging to this depot'),
      '#default_value' => TRUE,
      '#description' => $this->t('The depot root folder is always preserved. Folders that still contain files are never deleted.'),
    ];

    if ($upload_count > 0 || ($scan['exists'] && $scan['files'] > 0)) {
      $form['delete_media_files'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Also delete all media and files belonging to this depot'),
        '#default_value' => FALSE,
        '#description' => $this->t('Deletes tracked media entities, their files on disk and their file records. Files still used by other content are kept. This cannot be undone.'),
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Are you sure you want to delete the depot %name?', [
      '%name' => $this->depot->name,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('This action cannot be undone. Upload tracking entries will be deleted. Empty folders belonging to this depot will be removed. Files are only deleted if you explicitly select the option below.');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return new Url('media_drop.depot_list');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $delete_empty_directories = (bool) $form_state->getValue('delete_empty_directories');
    $delete_media_files = (bool) $form_state->getValue('delete_media_files');

    // Clean up before removing the depot row and its tracking entries, because
    // the cleanup service uses both to find media and folders.
    $result = NULL;
    if ($delete_empty_directories || $delete_media_files) {
      $result = $this->cleanupService->cleanupDepot($this->depot, [
        'delete_empty_directories' => $delete_empty_directories,
        'delete_media_files' => $delete_media_files,
      ]);
    }

    // Delete upload entries and the depot.
    $this->database->delete('media_drop_uploads')
      ->condition('depot_id', $this->depot->id)
      ->execute();

    $this->database->delete('media_drop_depots')
      ->condition('id', $this->depot->id)
      ->execute();

    $this->messenger()->addStatus($this->t('The depot %name has been deleted.', [
      '%name' => $this->depot->name,
    ]));

    if ($result !== NULL) {
      if ($result['media_deleted'] > 0) {
        $this->messenger()->addStatus($this->t('Deleted @media media item(s) and @files file(s).', [
          '@media' => $result['media_deleted'],
          '@files' => $result['files_deleted'],
        ]));
      }
      elseif ($result['files_deleted'] > 0) {
        $this->messenger()->addStatus($this->t('Deleted @count file(s).', [
          '@count' => $result['files_deleted'],
        ]));
      }

      if ($result['files_retained'] > 0) {
        $this->messenger()->addWarning($this->t('Kept @count file(s) because they are still used by other content.', [
          '@count' => $result['files_retained'],
        ]));
      }

      if ($result['directories'] > 0 || $result['terms'] > 0) {
        $this->messenger()->addStatus($this->t('Removed @directories empty folder(s) and @terms empty directory item(s).', [
          '@directories' => $result['directories'],
          '@terms' => $result['terms'],
        ]));
      }

      if ($result['files_remaining'] > 0) {
        $this->messenger()->addWarning($this->t('@count file(s) remain in the depot directory. Files still used elsewhere were kept.', [
          '@count' => $result['files_remaining'],
        ]));
      }
    }

    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
