<?php

namespace Drupal\media_drop\Form;

use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\media_drop\Service\DepotCleanupService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Cleanup form for a depot.
 */
class DepotCleanupForm extends FormBase {

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The depot cleanup service.
   *
   * @var \Drupal\media_drop\Service\DepotCleanupService
   */
  protected $cleanupService;

  /**
   * Constructs a new DepotCleanupForm.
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
    return 'media_drop_depot_cleanup_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, $depot_id = NULL) {
    $depot = $this->loadDepot($depot_id);

    if (!$depot) {
      $this->messenger()->addError($this->t('Depot not found.'));
      $form_state->setRedirect('media_drop.depot_list');
      return [];
    }

    $scan = $this->cleanupService->scanDepot($depot);
    $media_count = $this->cleanupService->countDepotMedia($depot);

    $form['depot_id'] = [
      '#type' => 'hidden',
      '#value' => $depot->id,
    ];

    $form['summary'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Depot: @name', ['@name' => $depot->name]),
      '#items' => [
        $this->t('Directory: @directory', ['@directory' => $depot->base_directory]),
        $this->t('Files on disk: @count', ['@count' => $scan['files']]),
        $this->t('Folders on disk: @count', ['@count' => $scan['directories']]),
        $this->t('Tracked media: @count', ['@count' => $media_count]),
      ],
    ];

    if ($media_count > 0) {
      $form['media_warning'] = [
        '#markup' => '<div class="messages messages--warning">' .
        $this->t('This depot contains @count tracked media item(s). Checking the option below permanently deletes the media entities and their files. This action cannot be undone.', [
          '@count' => $media_count,
        ]) .
        '</div>',
      ];
    }

    $form['delete_empty_directories'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Delete empty folders and empty directory items'),
      '#default_value' => TRUE,
      '#description' => $this->t('The depot root folder is always preserved. Folders that still contain files are never deleted.'),
    ];

    if ($media_count > 0 || ($scan['exists'] && $scan['files'] > 0)) {
      $form['delete_media_files'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Delete media and files belonging to this depot'),
        '#default_value' => FALSE,
        '#description' => $this->t('Deletes tracked media entities, their files on disk and their file records. Files still used by other content are kept.'),
      ];
    }

    $form['actions'] = [
      '#type' => 'actions',
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Run cleanup'),
      '#button_type' => 'danger',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('media_drop.depot_list'),
      '#attributes' => ['class' => ['button']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $depot_id = $form_state->getValue('depot_id');
    $depot = $this->loadDepot($depot_id);

    if (!$depot) {
      $this->messenger()->addError($this->t('Depot not found.'));
      $form_state->setRedirect('media_drop.depot_list');
      return;
    }

    $result = $this->cleanupService->cleanupDepot($depot, [
      'delete_empty_directories' => (bool) $form_state->getValue('delete_empty_directories'),
      'delete_media_files' => (bool) $form_state->getValue('delete_media_files'),
    ]);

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
    elseif ($result['media_deleted'] === 0 && $result['files_deleted'] === 0 && $result['directories'] === 0 && $result['terms'] === 0) {
      $this->messenger()->addStatus($this->t('Cleanup complete. Nothing was deleted.'));
    }

    $form_state->setRedirect('media_drop.depot_cleanup', ['depot_id' => $depot->id]);
  }

  /**
   * Loads a depot row.
   */
  protected function loadDepot($depot_id) {
    if (empty($depot_id)) {
      return NULL;
    }

    return $this->database->select('media_drop_depots', 'd')
      ->fields('d')
      ->condition('id', $depot_id)
      ->execute()
      ->fetchObject();
  }

}
