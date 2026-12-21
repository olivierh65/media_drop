<?php

namespace Drupal\media_drop\Controller;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\file\FileRepositoryInterface;
use Drupal\media\Entity\Media;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\Core\Access\AccessResult;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\media_album_av_common\Service\AlbumMediaManager;
use Drupal\media_album_av_common\Service\AlbumStorageResolver;
use Drupal\media_album_av_common\Service\MediaSaver;
use Drupal\media_album_av_common\Service\MediaProcessingService;
use Drupal\media_album_av_common\Service\MediaUploadService;
use Drupal\media_album_av_common\Service\UploadProgressService;
use Drupal\media_album_av_common\Service\DirectoryService;
use Drupal\media_album_s3\Service\RemoteFileStatusService;
use Drupal\media_drop\Service\NotificationService;
use Psr\Log\LoggerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\image\Entity\ImageStyle;

/**
 * Controller for media upload interface.
 */
class UploadController extends ControllerBase {

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The file repository service.
   *
   * @var \Drupal\file\FileRepositoryInterface
   */
  protected $fileRepository;

  /**
   * The MIME type guesser.
   *
   * @var \Symfony\Component\Mime\MimeTypeGuesserInterface
   */
  protected $mimeTypeGuesser;

  /**
   * The file URL generator.
   *
   * @var \Drupal\Core\File\FileUrlGeneratorInterface
   */
  protected $fileUrlGenerator;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected $requestStack;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The taxonomy service.
   *
   * The service is aliased to media_album_av_common.directory_service.
   *
   * @var \Drupal\media_album_av_common\Service\DirectoryService
   */
  protected $taxonomyService;

  /**
   * The notification service.
   *
   * @var \Drupal\media_drop\Service\NotificationService
   */
  protected $notificationService;

  /**
   * The directory service.
   *
   * @var \Drupal\media_album_av_common\Service\DirectoryService
   */
  protected $directoryService;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * The album storage resolver.
   *
   * @var \Drupal\media_album_av_common\Service\AlbumStorageResolver
   */
  protected $albumStorageResolver;

  /**
   * The album media manager.
   *
   * @var \Drupal\media_album_av_common\Service\AlbumMediaManager
   */
  protected $albumMediaManager;

  /**
   * The authoritative remote file status service.
   *
   * Optional: NULL when the media_album_s3 module is not enabled.
   *
   * @var \Drupal\media_album_s3\Service\RemoteFileStatusService|null
   */
  protected $remoteFileStatus;

  /**
   * Shared upload transport service (media_album_av_common).
   *
   * @var \Drupal\media_album_av_common\Service\MediaUploadService
   */
  protected $mediaUploadService;

  /**
   * Shared upload progress service (media_album_av_common).
   *
   * @var \Drupal\media_album_av_common\Service\UploadProgressService
   */
  protected $uploadProgressService;

  /**
   * Shared media saver (media_album_av_common), for local EXIF rotation
   * and for suppressing the source-reading presave hooks on the
   * bookkeeping save of a deferred media.
   *
   * @var \Drupal\media_album_av_common\Service\MediaSaver|null
   */
  protected $mediaSaver;

  /**
   * Deferred-processing service (media_album_av_common), when available.
   *
   * @var \Drupal\media_album_av_common\Service\MediaProcessingService|null
   */
  protected $mediaProcessingService;

  /**
   * Constructs a new UploadController.
   */
  public function __construct(
    Connection $database,
    EntityTypeManagerInterface $entity_type_manager,
    FileSystemInterface $file_system,
    FileRepositoryInterface $fileRepository,
    $mimeTypeGuesser,
    $fileUrlGenerator,
    RequestStack $request_stack,
    TimeInterface $time,
    ModuleHandlerInterface $module_handler,
    DirectoryService $taxonomy_service,
    NotificationService $notification_service,
    DirectoryService $directory_service,
    LoggerInterface $logger,
    MessengerInterface $messenger,
    AlbumStorageResolver $album_storage_resolver,
    AlbumMediaManager $album_media_manager,
    MediaUploadService $media_upload_service,
    UploadProgressService $upload_progress_service,
    ?MediaSaver $media_saver = NULL,
    ?MediaProcessingService $media_processing_service = NULL,
    ?RemoteFileStatusService $remote_file_status = NULL,
  ) {
    $this->database = $database;
    $this->entityTypeManager = $entity_type_manager;
    $this->fileSystem = $file_system;
    $this->fileRepository = $fileRepository;
    $this->mimeTypeGuesser = $mimeTypeGuesser;
    $this->fileUrlGenerator = $fileUrlGenerator;
    $this->requestStack = $request_stack;
    $this->time = $time;
    $this->moduleHandler = $module_handler;
    $this->taxonomyService = $taxonomy_service;
    $this->notificationService = $notification_service;
    $this->directoryService = $directory_service;
    $this->logger = $logger;
    $this->messenger = $messenger;
    $this->albumStorageResolver = $album_storage_resolver;
    $this->albumMediaManager = $album_media_manager;
    $this->mediaUploadService = $media_upload_service;
    $this->uploadProgressService = $upload_progress_service;
    $this->mediaSaver = $media_saver;
    $this->mediaProcessingService = $media_processing_service;
    $this->remoteFileStatus = $remote_file_status;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('database'),
      $container->get('entity_type.manager'),
      $container->get('file_system'),
      $container->get('file.repository'),
      $container->get('file.mime_type.guesser'),
      $container->get('file_url_generator'),
      $container->get('request_stack'),
      $container->get('datetime.time'),
      $container->get('module_handler'),
      $container->get('media_drop.taxonomy_service'),
      $container->get('media_drop.notification_service'),
      $container->get('media_album_av_common.directory_service'),
      $container->get('logger.factory')->get('media_drop'),
      $container->get('messenger'),
      $container->get('media_album_av_common.album_storage_resolver'),
      $container->get('media_album_av_common.album_media_manager'),
      $container->get('media_album_av_common.media_upload'),
      $container->get('media_album_av_common.upload_progress'),
      $container->has('media_album_av_common.media_saver') ? $container->get('media_album_av_common.media_saver') : NULL,
      $container->has('media_album_av_common.media_processing') ? $container->get('media_album_av_common.media_processing') : NULL,
      $container->has('media_album_s3.remote_file_status') ? $container->get('media_album_s3.remote_file_status') : NULL,
    );
  }

  /**
   * Upload page for a depot.
   */
  public function uploadPage($depot_token) {
    $depot = $this->loadDepotByToken($depot_token);

    if (!$depot) {
      return [
        '#markup' => '<p>' . $this->t('Depot not found or inactive.') . '</p>',
      ];
    }

    // Perform maintenance: recreate deleted directories and cleanup missing media.
    $this->recreateDeletedDirectories($depot);
    $this->cleanupMissingMedia($depot);

    // Check upload permission early.
    if (!$this->currentUser()->hasPermission('upload media to depots')) {
      $this->logger->warning('User @uid attempted to access upload page without permission for depot @depot', [
        '@uid' => $this->currentUser()->id(),
        '@depot' => $depot_token,
      ]);
      return [
        '#markup' => '<p>' . $this->t('You do not have permission to access this page.') . '</p>',
      ];
    }

    $is_anonymous = $this->currentUser()->isAnonymous();
    $can_upload = $this->currentUser()->hasPermission('upload media to depots');
    $can_view = $this->currentUser()->hasPermission('view own uploaded media');
    $can_create_folder = $this->currentUser()->hasPermission('create depot folders');
    $can_delete = $this->currentUser()->hasPermission('delete own uploaded media');

    $allowed_extensions = $this->config('media_drop.settings')->get('allowed_extensions');
    $accepted_files = '';
    if ($allowed_extensions) {
      $extensions = array_map('trim', explode(' ', trim($allowed_extensions)));
      $extensions = array_filter($extensions, function ($ext) {
        return !empty($ext);
      });
      $accepted_files = implode(',', array_map(function ($ext) {
        return '.' . ltrim($ext, '.');
      }, $extensions));
    }
    else {
      $accepted_files = 'image/*,video/*';
    }

    // Build the page structure.
    $build = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'media-drop-upload-container',
        'class' => ['media-drop-interface'],
      ],
    ];

    // Header.
    $build['header'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#attributes' => ['class' => ['media-drop-header']],
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'h1',
        '#value' => $this->t('Drop your media: @depot', ['@depot' => $depot->name]),
      ],
    ];

    // User info section.
    $build['user_info'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['media-drop-user-info']],
    ];

    $build['user_info']['label'] = [
      '#type' => 'html_tag',
      '#tag' => 'label',
      '#attributes' => ['for' => 'user-name-input'],
      '#value' => $this->t('Your identifiant') . ' :',
    ];

    $build['user_info']['user_name'] = [
      '#type' => 'textfield',
      '#default_value' => $is_anonymous ? '' : $this->currentUser()->getAccountName(),
      '#attributes' => [
        'id' => 'user-name-input',
        'placeholder' => $this->t('Enter your name'),
        'required' => 'required',
      ],
    ];

    if (!$is_anonymous) {
      $build['user_info']['user_name']['#attributes']['readonly'] = 'readonly';
    }

    if ($is_anonymous) {
      $build['user_info']['save_button'] = [
        '#type' => 'button',
        '#value' => $this->t('Save'),
        '#attributes' => [
          'id' => 'save-user-name',
          'class' => ['button'],
        ],
      ];
    }

    // Folder section.
    if ($can_create_folder) {
      $build['folder_section'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['media-drop-folder-section']],
      ];

      $build['folder_section']['label'] = [
        '#type' => 'html_tag',
        '#tag' => 'label',
        '#value' => $this->t('Organize in a sub-folder (optional)') . ' :',
      ];

      $build['folder_section']['folder_controls'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['folder-controls']],
      ];

      $build['folder_section']['folder_controls']['folder_select'] = [
        '#type' => 'select',
        '#options' => ['' => $this->t('-- Main folder --')],
        '#attributes' => ['id' => 'folder-select'],
      ];

      $build['folder_section']['folder_controls']['create_folder'] = [
        '#type' => 'button',
        '#value' => $this->t('Create folder'),
        '#attributes' => [
          'id' => 'create-folder',
          'class' => ['button'],
        ],
      ];

      $build['folder_section']['new_folder_form'] = [
        '#type' => 'container',
        '#attributes' => [
          'id' => 'new-folder-form',
          'style' => 'display: none;',
        ],
      ];

      $build['folder_section']['new_folder_form']['new_folder_name'] = [
        '#type' => 'textfield',
        '#width' => 20,
        '#attributes' => [
          'id' => 'new-folder-name',
          'placeholder' => $this->t('Folder name'),
        ],
      ];

      $build['folder_section']['new_folder_form']['confirm_folder'] = [
        '#type' => 'button',
        '#value' => $this->t('Create'),
        '#attributes' => [
          'id' => 'confirm-folder',
          'class' => ['button', 'button--primary'],
        ],
      ];

      $build['folder_section']['new_folder_form']['cancel_folder'] = [
        '#type' => 'button',
        '#value' => $this->t('Cancel'),
        '#attributes' => [
          'id' => 'cancel-folder',
          'class' => ['button'],
        ],
      ];
    }

    // Dropzone section.
    if ($can_upload) {
      $build['dropzone'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['media-drop-dropzone']],
      ];

      // Folder hierarchy option for recursive drag & drop.
      $build['dropzone']['preserve_hierarchy'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Preserve folder hierarchy'),
        '#name' => 'preserve_hierarchy',
        '#default_value' => FALSE,
        '#attributes' => ['id' => 'preserve-hierarchy'],
        '#description' => $this->t('When checked, the folder structure of dropped folders is recreated in Manage Media. When unchecked, all files are uploaded to the currently selected folder.'),
        '#description_display' => 'after',
      ];

      // Optional perceptual fingerprint, computed from the local temp file.
      if ($this->moduleHandler->moduleExists('media_album_av_phash')) {
        $build['dropzone']['compute_phash'] = [
          '#type' => 'checkbox',
          '#title' => $this->t('Compute perceptual hash (pHash) on upload'),
          '#name' => 'compute_phash',
          '#default_value' => FALSE,
          '#attributes' => ['id' => 'compute-phash'],
          '#description' => $this->t('For images: calculate the perceptual fingerprint now, while the uploaded file is still local, and store it on the media (similar-image detection in the light table).'),
          '#description_display' => 'after',
        ];
      }

      $build['dropzone']['form'] = [
        '#type' => 'html_tag',
        '#tag' => 'form',
        '#attributes' => [
          'action' => Url::fromRoute('media_drop.ajax_upload', ['depot_token' => $depot_token])->toString(),
          'class' => ['dropzone'],
          'id' => 'media-dropzone',
        ],
        'message' => [
          '#type' => 'html_tag',
          '#tag' => 'div',
          '#attributes' => ['class' => ['dz-message']],
          '#value' => $this->t('Drag and drop your photos and videos here or click to select'),
        ],
      ];
    }
    else {
      $build['no_permission'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['media-drop-no-permission']],
        'message' => [
          '#markup' => '<p>' . $this->t('You do not have permission to drop media.') . '</p>',
        ],
      ];
    }

    // Gallery section.
    if ($can_view) {
      $build['gallery'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['media-drop-gallery']],
      ];

      $build['gallery']['title'] = [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => $this->t('Your dropped media'),
      ];

      $build['gallery']['media_grid'] = [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => [
          'id' => 'media-gallery',
          'class' => ['media-grid'],
        ],
      ];
    }

    // Attach libraries.
    $build['#attached']['library'][] = 'media_drop/dropzone';
    $build['#attached']['library'][] = 'media_drop/upload_interface';

    $photo_settings = $this->directoryService->getMediaSourceFieldSettings($depot->default_media_type);
    $video_settings = $this->directoryService->getMediaSourceFieldSettings($depot->video_media_type);

    // Optional album context: when the deposit is opened from an album, the
    // per-album storage policy (scheme + directory) wins over the depot one.
    $album_id = $this->getAlbumIdFromRequest($this->requestStack->getCurrentRequest());
    $album_query = $album_id !== NULL ? ['query' => ['album_id' => $album_id]] : [];
    $album_policy = $this->albumStorageResolver->resolve($album_id);

    // Pass settings to JavaScript.
    $chunk_mb = (int) (\Drupal::config('media_album_av.settings')->get('upload_chunk_size_mb') ?? 2);
    $chunk_mb = max(1, min(64, $chunk_mb));
    $build['#attached']['drupalSettings']['media_drop'] = [
      'depot_token' => $depot_token,
      'depot_name' => $depot->name,
      'album_id' => $album_id,
      'storage_scheme' => $album_policy['scheme'],
      'thumbnail_storage' => $album_policy['thumbnail_storage'],
      'chunk_size' => $chunk_mb * 1024 * 1024,
      'max_file_size' => max(
        (int) $photo_settings['max_filesize'],
        (int) $video_settings['max_filesize']
      ) ?: 125,
      'max_photo_size' => (int) $photo_settings['max_filesize'] ?: 50,
      'max_video_size' => (int) $video_settings['max_filesize'] ?: 250,
      'accepted_files' => $accepted_files,
      'upload_url' => Url::fromRoute('media_drop.ajax_upload', ['depot_token' => $depot_token], $album_query)->toString(),
      'check_duplicate_url' => Url::fromRoute('media_drop.ajax_check_duplicate', ['depot_token' => $depot_token], $album_query)->toString(),
      'upload_progress_url' => Url::fromRoute('media_drop.ajax_upload_progress', ['depot_token' => $depot_token, 'token' => '__TOKEN__'])->toString(),
      'create_folder_url' => Url::fromRoute('media_drop.ajax_create_folder', ['depot_token' => $depot_token])->toString(),
      'list_folders_url' => Url::fromRoute('media_drop.ajax_list_folders', ['depot_token' => $depot_token])->toString(),
      'list_media_url' => Url::fromRoute('media_drop.ajax_list_media', ['depot_token' => $depot_token])->toString(),
      'delete_media_url' => Url::fromRoute('media_drop.ajax_delete_media', ['depot_token' => $depot_token, 'media_id' => '__MEDIA_ID__'])->toString(),
      'trigger_notification_url' => Url::fromRoute('media_drop.ajax_trigger_notification', ['depot_token' => $depot_token])->toString(),
      'can_upload' => $can_upload,
      'can_delete' => $can_delete,
      'can_create_folder' => $can_create_folder,
      'can_view' => $can_view,
      'is_anonymous' => $is_anonymous,
      'user_name' => $is_anonymous ? '' : $this->currentUser()->getAccountName(),
    ];

    return $build;
  }

  /**
   * Upload AJAX handler.
   */
  public function ajaxUpload($depot_token, Request $request) {
    $depot = $this->loadDepotByToken($depot_token);

    if (!$depot) {
      $this->logger->error('Depot not found for token: @token', ['@token' => $depot_token]);
      return new JsonResponse(['error' => $this->t('Depot not found.')], 404);
    }

    // Check permissions - mandatory check.
    if (!$this->currentUser()->hasPermission('upload media to depots')) {
      $this->logger->warning('User @uid denied upload permission for depot @depot', [
        '@uid' => $this->currentUser()->id(),
        '@depot' => $depot->id,
      ]);
      return new JsonResponse(['error' => $this->t('Permission denied.')], 403);
    }

    // $files = $request->files->get('file');
    $this->progressPhase($request, 'receiving', (string) $this->t('Receiving…'));
    $files = [];
    $user_name = $request->request->get('user_name');
    $subfolder = $request->request->get('subfolder', '');
    $preserve_hierarchy = (bool) $request->request->get('preserve_hierarchy', FALSE);
    $relative_path = $preserve_hierarchy ? (string) $request->request->get('relative_path', '') : '';

    // For anonymous users, the name is required.
    if ($this->currentUser()->isAnonymous() && empty($user_name)) {
      return new JsonResponse(['error' => $this->t('Please enter your name.')], 400);
    }

    if (!$user_name) {
      $user_name = $this->currentUser()->getAccountName();
    }

    // Sanitize username for use as folder name.
    $safe_user_name = preg_replace('/[^a-z0-9_\-\.]/', '_', strtolower($user_name));

    // Build the folder hierarchy from the optional dropdown subfolder and the
    // relative path of a recursively uploaded folder (e.g. "Wedding/Day 1").
    $folder_segments = $this->getUploadFolderSegments($subfolder, $relative_path);
    $safe_subfolder = $folder_segments ?: NULL;

    // Build destination path from the taxonomy tree: the taxonomy hierarchy
    // IS the directory hierarchy. The depot term is the root, then the user
    // folder, then the optional subfolder. When an album context is provided,
    // the album's storage scheme and directory take precedence.
    $album_id = $this->getAlbumIdFromRequest($request);
    $destination = $this->resolveUploadDestination($depot, $album_id, $safe_user_name, $safe_subfolder);

    // Check if we can write to destination.
    try {
      $this->fileSystem->prepareDirectory($destination, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to prepare directory @dest: @error', [
        '@dest' => $destination,
        '@error' => $e->getMessage(),
      ]);
      return new JsonResponse(['error' => $this->t('Cannot write to upload directory.')], 500);
    }

    // Collect the uploaded file (chunked or plain) via the shared
    // media_album_av_common transport service.
    $files = $this->mediaUploadService->collectUploadedFiles($request);

    $results = [];
    // Accumulate files for single notification email.
    $uploaded_files_for_notification = [];
    // One batch per deposit request: the batch notification email is
    // sent by media_drop_entity_update() once every media of the batch
    // has been enriched by the background worker (status "ready").
    $batch_id = uniqid('batch_', TRUE);
    $compute_phash_requested = filter_var($request->request->get('compute_phash', '0'), FILTER_VALIDATE_BOOLEAN);

    if (!is_array($files)) {
      $files = [$files];
    }

    foreach ($files as $file_name) {
      if (!$file_name) {
        continue;
      }
      $file = new UploadedFile(
        $file_name['tmpPath'],
        $file_name['originalName'],
        $file_name['mimeType'] ?? NULL,
        ($file_name['errorCode'] ?? NULL) === NULL ? NULL : 0,
        TRUE
      );
      try {
        // Validate file existence and readability.
        if (!$file->isValid()) {
          $error_msg = $file->getErrorMessage();
          $this->logger->warning('File upload error for @file: @error', [
            '@file' => $file->getClientOriginalName(),
            '@error' => $error_msg,
          ]);
          $results[] = [
            'success' => FALSE,
            'filename' => $file->getClientOriginalName(),
            'error' => $error_msg,
          ];
          continue;
        }

        // Get file information BEFORE manipulation.
        // Strip any directory component from the client-supplied name so
        // it can never traverse outside the destination directory when
        // used to build $destination_uri (storeFileData() sink below). This
        // covers both the single-upload client name and the chunked
        // 'dzuploadname' request parameter, which both flow through here.
        $filename = basename(str_replace('\\', '/', (string) $file->getClientOriginalName()));
        if ($filename === '' || $filename === '.' || $filename === '..') {
          $results[] = [
            'success' => FALSE,
            'filename' => $filename,
            'error' => $this->t('Invalid file name.'),
          ];
          continue;
        }
        $destination_uri = $destination . '/' . $filename;

        // Check if file already exists with same size (duplicate check).
        // Duplicate is checked on JS side, but we keep this as a server-side fallback.
        $duplicate_check = $this->checkDuplicateFile($destination_uri, $file->getSize());
        if ($duplicate_check['exists']) {
          $this->logger->notice('Duplicate file detected: @file (size: @size)', [
            '@file' => $filename,
            '@size' => $file->getSize(),
          ]);
          $results[] = [
            'success' => FALSE,
            'filename' => $filename,
            'error' => $this->t('This file already exists in the destination folder.'),
            'is_duplicate' => TRUE,
          ];
          continue;
        }

        // Guess MIME type (shared transport logic: client type, then
        // extension, then sniffing the temporary file).
        $mime_type = $this->mediaUploadService->guessMimeType($file->getClientMimeType(), $filename, $file->getRealPath());

        // Determine media type based on MIME type.
        $media_type = $this->getMediaTypeForMime($mime_type, $depot);

        if (!$media_type) {
          $this->logger->notice('Unsupported MIME type @mime for file @file', [
            '@mime' => $mime_type,
            '@file' => $filename,
          ]);
          $results[] = [
            'success' => FALSE,
            'filename' => $filename,
            'error' => $this->t('Unsupported file type: @mime', ['@mime' => $mime_type]),
          ];
          continue;
        }

        // Deferred processing applies when the bundle carries a field of
        // type media_album_av_processing_status (discovered by type).
        // Detection happens by bundle name only through the shared
        // service; bundles without the field keep the historical
        // synchronous processing below.
        $status_field = $this->mediaProcessingService?->findStatusFieldName($media_type);
        $deferred = $status_field !== NULL;
        if (!$deferred) {
          $this->logger->notice('Bundle @bundle has no processing-status field; synchronous processing kept for @file', [
            '@bundle' => $media_type,
            '@file' => $filename,
          ]);
        }
        else {
          // Rotate on the local temp file before the copy to the final
          // scheme (in-place, exact same treatment as the MediaSaver
          // staging pipeline): avoids a second read of the stored file.
          $local_tmp = $file->getRealPath();
          if ($local_tmp && $this->mediaSaver) {
            $this->mediaSaver->applyExifOrientation($local_tmp);
          }
        }

        // Copy uploaded file to final destination
        // via MediaUploadService/MediaSaver, which preserves the name and MIME type.
        $data = file_get_contents($file->getRealPath());
        if ($data === FALSE) {
          $this->logger->error('Failed to read uploaded file: @file', ['@file' => $filename]);
          $results[] = [
            'success' => FALSE,
            'filename' => $filename,
            'error' => $this->t('Error reading the file.'),
          ];
          continue;
        }

        $this->progressPhase($request, 'storing', (string) $this->t('Saving file…'));
        $file_entity = $this->mediaUploadService->storeFileData($data, $destination_uri);

        if (!$file_entity) {
          $this->logger->error('Failed to save file to destination: @dest', ['@dest' => $destination_uri]);
          $results[] = [
            'success' => FALSE,
            'filename' => $filename,
            'error' => $this->t('Error saving the file.'),
          ];
          continue;
        }

        // Create media entity.
        $media_values = [
          'bundle' => $media_type,
          'name' => $filename,
          'uid' => $this->currentUser()->id(),
        ];

        $directory_tid = NULL;
        // Handle Media Directories taxonomy assignment.
        if ($this->moduleHandler->moduleExists('media_directories')) {
          // Auto-create the structure for the user folder and each nested
          // subfolder uploaded recursively.
          $directory_tid = $this->taxonomyService->ensureDirectoryTerm(
            $depot->id,
            $safe_user_name,
            $safe_subfolder
          );

          // If no term was found/created yet (e.g. no subfolder, or auto-create is off),
          // fall back to the depot's base directory setting.
          if (!$directory_tid && !empty($depot->media_directory)) {
            $directory_tid = $depot->media_directory;
          }
        }

        if ($directory_tid) {
          // The field name 'directory' is the default for the media_directories module.
          $media_values['directory'] = ['target_id' => $directory_tid];
        }

        $this->progressPhase($request, 'creating', (string) $this->t('Creating media…'));
        $media = Media::create($media_values);

        // Find the appropriate file field.
        $field_name = $this->getMediaSourceField($media_type);
        if ($field_name) {
          $media->set($field_name, $file_entity->id());
        }

        if ($deferred) {
          // Background enrichment: mark pending, save without triggering
          // the source-reading presave hooks (ffmpeg thumbnail, EXIF
          // download), then enqueue. The worker computes thumbnail, EXIF
          // fields and the optional pHash from a local copy.
          $media->set($status_field, MediaProcessingService::STATUS_PENDING);
          MediaSaver::$suppressSourceReadHooks = TRUE;
          try {
            $media->save();
          }
          finally {
            MediaSaver::$suppressSourceReadHooks = FALSE;
          }
          $this->mediaProcessingService->enqueue($media, ['compute_phash' => $compute_phash_requested]);
        }
        else {
          // Historical synchronous path (bundle without the status
          // field): optional perceptual fingerprint from the local temp
          // file, then a normal save (presave hooks run as before).
          if ($compute_phash_requested) {
            $this->progressPhase($request, 'hashing', (string) $this->t('Calculating hash…'));
            $phash = $this->mediaUploadService->computePhashForLocalFile($file->getRealPath() ?: NULL, $media_type);
            if ($phash !== NULL && $media->hasField('field_media_album_av_phash')) {
              $media->set('field_media_album_av_phash', $phash);
            }
          }
          $media->save();
        }

        // If an album context is present, attach the media to the album.
        if ($album_id !== NULL) {
          try {
            $this->progressPhase($request, 'attaching', (string) $this->t('To album…'));
            $this->albumMediaManager->addMediaToAlbum($media->id(), $album_id);
          }
          catch (\Exception $e) {
            $this->logger->warning('Could not attach media @mid to album @aid: @msg', [
              '@mid' => $media->id(),
              '@aid' => $album_id,
              '@msg' => $e->getMessage(),
            ]);
          }
        }

        $this->progressPhase($request, 'done', (string) ($album_id !== NULL ? $this->t('To album') : $this->t('Transferred')));

        // Record the upload in the tracking table.
        $session_id = $this->getSessionId();
        $this->database->insert('media_drop_uploads')
          ->fields([
            'depot_id' => $depot->id,
            'media_id' => $media->id(),
            'uid' => $this->currentUser()->id(),
            'user_name' => $user_name,
            'session_id' => $session_id,
            'subfolder' => substr($folder_segments ? implode('/', $folder_segments) : (string) $subfolder, 0, 255),
            'created' => $this->time->getRequestTime(),
            'processing_status' => $deferred ? MediaProcessingService::STATUS_PENDING : MediaProcessingService::STATUS_READY,
            'compute_phash' => $compute_phash_requested ? 1 : 0,
            'batch_id' => $batch_id,
            'notified' => 0,
          ])
          ->execute();

        // Accumulate for notification email.
        $uploaded_files_for_notification[] = [
          'filename' => $filename,
          'user_name' => $user_name,
          'media' => $media,
        ];

        $results[] = [
          'success' => TRUE,
          'filename' => $filename,
          'media_id' => $media->id(),
          // Deferred media has no real thumbnail yet: the client preview
          // stands until the worker publishes it, except for a video which
          // gets the generic video icon (see getMediaThumbnail()).
          'thumbnail' => $this->getMediaThumbnail($media),
          'status' => $deferred ? MediaProcessingService::STATUS_PENDING : MediaProcessingService::STATUS_READY,
        ];

        $this->logger->info('File @file uploaded successfully by user @user to depot @depot', [
          '@file' => $filename,
          '@user' => $user_name,
          '@depot' => $depot->id,
        ]);

      }
      catch (\Exception $e) {
        $filename = isset($file) ? $file->getClientOriginalName() : 'unknown';
        $this->logger->error('Exception during file upload for @file: @error', [
          '@file' => $filename,
          '@error' => $e->getMessage(),
        ]);
        $results[] = [
          'success' => FALSE,
          'filename' => $filename,
          'error' => $this->t('Upload error: @error', ['@error' => $e->getMessage()]),
        ];
      }
    }
    // Send a single notification email with all uploaded files.
    // send one mail per upload batch.
    /* if (!empty($uploaded_files_for_notification)) {
    $this->notificationService->notifyUploadBatch($depot, $uploaded_files_for_notification);
    } */

    return new JsonResponse(['results' => $results]);
  }

  /**
   * Lists subfolders for the current user.
   */
  public function listFolders($depot_token, Request $request) {
    $depot = $this->loadDepotByToken($depot_token);
    if (!$depot) {
      return new JsonResponse(['error' => $this->t('Depot not found.')], 404);
    }

    $user_name = '';
    if ($this->currentUser()->isAnonymous()) {
      $user_name = $request->query->get('user_name');
    }
    else {
      $user_name = $this->currentUser()->getAccountName();
    }

    if (empty($user_name)) {
      return new JsonResponse(['folders' => []]);
    }

    $safe_user_name = preg_replace('/[^a-z0-9_\-\.]/', '_', strtolower($user_name));
    // Keep the stream wrapper URI: realpath() is FALSE for albumav://.
    $user_directory = $depot->base_directory . '/' . $safe_user_name;

    $folders = [];
    if (is_dir($user_directory)) {
      $files = @scandir($user_directory);
      foreach ((array) $files as $file) {
        if ($file !== '.' && $file !== '..' && is_dir($user_directory . '/' . $file)) {
          // For simplicity, we use the sanitized name as both value and text.
          $folders[] = [
            'safe_name' => $file,
            'name' => $file,
          ];
        }
      }
    }

    return new JsonResponse(['folders' => $folders]);
  }

  /**
   * Create a subfolder.
   */
  public function createFolder($depot_token, Request $request) {
    $depot = $this->loadDepotByToken($depot_token);

    if (!$depot) {
      return new JsonResponse(['error' => $this->t('Depot not found.')], 404);
    }

    $folder_name = $request->request->get('folder_name');
    $user_name = $request->request->get('user_name');

    if (empty($folder_name)) {
      return new JsonResponse(['error' => $this->t('Folder name required.')], 400);
    }

    if ($this->currentUser()->isAnonymous() && empty($user_name)) {
      return new JsonResponse(['error' => $this->t('Please enter your name.')], 400);
    }

    if (!$user_name) {
      $user_name = $this->currentUser()->getAccountName();
    }

    $safe_user_name = preg_replace('/[^a-z0-9_\-\.]/', '_', strtolower($user_name));
    $safe_folder_name = preg_replace('/[^a-z0-9_\-\.]/', '_', strtolower($folder_name));

    // Build destination path from the taxonomy tree: the taxonomy hierarchy
    // IS the directory hierarchy.
    $destination = $this->buildTaxonomyDestination($depot, $safe_user_name, $safe_folder_name);
    if ($destination === NULL) {
      $destination = $depot->base_directory . '/' . $safe_user_name . '/' . $safe_folder_name;
    }

    try {
      $this->fileSystem->prepareDirectory($destination, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

      // Create taxonomy term if Media Directories is enabled.
      if ($this->moduleHandler->moduleExists('media_directories')) {
        $this->taxonomyService->ensureDirectoryTerm(
          $depot->id,
          $safe_user_name,
          $safe_folder_name
        );
      }

      return new JsonResponse([
        'success' => TRUE,
        'folder_name' => $folder_name,
        'safe_folder_name' => $safe_folder_name,
      ]);
    }
    catch (\Exception $e) {
      return new JsonResponse(['error' => $e->getMessage()], 500);
    }
  }

  /**
   * List media uploaded by the user.
   */
  public function listMedia($depot_token, Request $request) {
    $depot = $this->loadDepotByToken($depot_token);

    if (!$depot) {
      return new JsonResponse(['error' => $this->t('Depot not found.')], 404);
    }

    // NOTE: Removed cleanupMissingMedia() call here to prevent deletion of media
    // that have been added to albums (which may have different file paths
    // than the depot directory structure).
    // The uploadPage() method still performs cleanup at page load time.
    $this->cleanupMissingMedia($depot, TRUE);
    $session_id = $this->getSessionId();
    $query = $this->database->select('media_drop_uploads', 'u')
      ->fields('u')
      ->condition('depot_id', $depot->id);

    if ($this->currentUser()->isAnonymous()) {
      $query->condition('session_id', $session_id);
    }
    else {
      $query->condition('uid', $this->currentUser()->id());
    }

    $uploads = $query->execute()->fetchAll();

    $media_list = [];
    foreach ($uploads as $upload) {
      $media = Media::load($upload->media_id);
      if ($media) {
        $source_field = $this->getMediaSourceField($media->bundle());
        if ($source_field && $media->hasField($source_field) && !$media->get($source_field)->isEmpty()) {
          $file = $media->get($source_field)->entity;
          if ($file) {
            $file_uri = $file->getFileUri();
            if (!str_starts_with($file_uri, $depot->base_directory)) {
              // The file is no longer in the depot directory - skip it.
              $this->database->delete('media_drop_uploads')
                ->condition('id', $upload->id)
                ->condition('media_id', $media->id())
                ->execute();
              continue;
            }
          }
        }
        // Processing status: the tracking-row mirror is kept in sync by
        // media_drop_entity_update(); fall back to the entity field.
        $status = $upload->processing_status ?? MediaProcessingService::STATUS_READY;
        if ($this->mediaProcessingService) {
          $status = $this->mediaProcessingService->getStatus($media);
        }
        if ($status === MediaProcessingService::STATUS_CANCELLED) {
          continue;
        }
        $media_list[] = [
          'id' => $media->id(),
          'name' => $media->label(),
          'subfolder' => $upload->subfolder,
          'created' => $upload->created,
          // No real thumbnail until the worker has enriched the media;
          // videos get the generic video icon in the meantime.
          'thumbnail' => $this->getMediaThumbnail($media),
          'status' => $status,
        ];
      }
    }

    return new JsonResponse(['media' => $media_list]);
  }

  /**
   * Delete a media.
   */
  public function deleteMedia($depot_token, $media_id) {
    $depot = $this->loadDepotByToken($depot_token);

    if (!$depot) {
      return new JsonResponse(['error' => $this->t('Depot not found.')], 404);
    }

    $session_id = $this->getSessionId();

    // Check that the user owns the media.
    $query = $this->database->select('media_drop_uploads', 'u')
      ->fields('u')
      ->condition('depot_id', $depot->id)
      ->condition('media_id', $media_id);

    if ($this->currentUser()->isAnonymous()) {
      $query->condition('session_id', $session_id);
    }
    else {
      $query->condition('uid', $this->currentUser()->id());
    }

    $upload = $query->execute()->fetchObject();

    if (!$upload) {
      return new JsonResponse(['error' => $this->t('Media not found or you don\'t have permission.')], 403);
    }

    // Deferred media (pending/processing/failed): flip to "cancelled"
    // first. The queue worker re-checks this status before starting and
    // before publishing, so it abandons its queue item instead of
    // resurrecting a deleted media. A still-queued item is harmless: it
    // will no-op on the cancelled status.
    $pre_status = $upload->processing_status ?? MediaProcessingService::STATUS_READY;
    if (in_array($pre_status, [MediaProcessingService::STATUS_PENDING, MediaProcessingService::STATUS_PROCESSING, MediaProcessingService::STATUS_FAILED], TRUE)) {
      $this->database->update('media_drop_uploads')
        ->fields(['processing_status' => MediaProcessingService::STATUS_CANCELLED])
        ->condition('id', $upload->id)
        ->execute();
      $pending_media = Media::load($media_id);
      if ($pending_media && $this->mediaProcessingService) {
        $this->mediaProcessingService->setStatus($pending_media, MediaProcessingService::STATUS_CANCELLED);
        MediaSaver::$suppressSourceReadHooks = TRUE;
        try {
          $pending_media->save();
        }
        catch (\Exception $e) {
          $this->logger->warning('Could not flag media @mid as cancelled: @msg', [
            '@mid' => $media_id,
            '@msg' => $e->getMessage(),
          ]);
        }
        finally {
          MediaSaver::$suppressSourceReadHooks = FALSE;
        }
      }
    }

    try {
      $media = Media::load($media_id);
      if ($media) {
        // Get files before deleting media.
        $files_to_delete = [];

        // Try to identify the file fields dynamically.
        $source_field = $media->getSource()->getConfiguration()['source_field'];
        if ($media->hasField($source_field) && !$media->get($source_field)->isEmpty()) {
          foreach ($media->get($source_field) as $field_item) {
            if ($field_item->entity) {
              $files_to_delete[] = $field_item->entity;
            }
          }
        }

        // Delete the media entity.
        $media->delete();

        // Delete physical files using Drupal File Repository.
        foreach ($files_to_delete as $file) {
          try {
            $media->get($source_field)->entity->delete();
            $this->logger->info('File deleted: ' . $file->getFilename());
          }
          catch (\Exception $e) {
            $this->logger->warning('Failed to delete file: ' . $file->getFilename() . ' - ' . $e->getMessage());
          }
        }
      }

      $this->database->delete('media_drop_uploads')
        ->condition('id', $upload->id)
        ->execute();

      return new JsonResponse(['success' => TRUE]);
    }
    catch (\Exception $e) {
      return new JsonResponse(['error' => $e->getMessage()], 500);
    }
  }

  /**
   * AJAX progress readout for one upload token (polled by the JS).
   */
  public function uploadProgress($depot_token, string $token) {
    $depot = $this->loadDepotByToken($depot_token);
    if (!$depot) {
      return new JsonResponse(['error' => (string) $this->t('Depot not found.')], 404);
    }
    if (!$this->checkUploadAccess($depot_token, $this->currentUser())->isAllowed()) {
      return new JsonResponse(['error' => (string) $this->t('Permission denied.')], 403);
    }
    $state = $this->uploadProgressService->getState($token);
    return new JsonResponse([
      'phase' => $state['phase'] ?? NULL,
      'text' => $state['text'] ?? NULL,
    ]);
  }

  /**
   * Records the current server-side phase for this request's token.
   */
  protected function progressPhase(Request $request, string $phase, ?string $text = NULL): void {
    $token = $request->request->get('upload_progress_token');
    $this->uploadProgressService->setPhase(is_string($token) ? $token : NULL, $phase, $text);
  }

  /**
   * Access control for upload.
   */
  public function checkUploadAccess($depot_token, AccountInterface $account) {
    $depot = $this->loadDepotByToken($depot_token);

    if (!$depot) {
      return AccessResult::forbidden('Depot not found.');
    }

    if (!$account->hasPermission('upload media to depots')) {
      return AccessResult::forbidden('Permission denied.');
    }

    return AccessResult::allowed();
  }

  /**
   * Load an depot by token.
   */
  protected function loadDepotByToken($token) {
    return $this->database->select('media_drop_depots', 'a')
      ->fields('a')
      ->condition('token', $token)
      ->condition('status', 1)
      ->execute()
      ->fetchObject();
  }

  /**
   * Get media type for a MIME type.
   */
  protected function getMediaTypeForMime($mime_type, $depot = NULL) {
    // If the depot has defined specific media types, use them as priority.
    if ($depot) {
      // For images.
      if (strpos($mime_type, 'image/') === 0 && !empty($depot->default_media_type)) {
        return $depot->default_media_type;
      }
      // For videos.
      if (strpos($mime_type, 'video/') === 0 && !empty($depot->video_media_type)) {
        return $depot->video_media_type;
      }
    }

    // Otherwise, use the default MIME mapping.
    $result = $this->database->select('media_drop_mime_mapping', 'm')
      ->fields('m', ['media_type'])
      ->condition('mime_type', $mime_type)
      ->execute()
      ->fetchField();

    return $result ?: NULL;
  }

  /**
   * Get the source field name for a media type.
   *
   * Delegates to the shared media_album_av_common upload service
   * (MediaSaver::resolveSourceField()).
   */
  protected function getMediaSourceField($media_type_id) {
    return $this->mediaUploadService->getMediaSourceField((string) $media_type_id);
  }

  /**
   * Get session ID.
   */
  protected function getSessionId() {
    if ($this->currentUser()->isAnonymous()) {
      $request = $this->requestStack->getCurrentRequest();
      $session = $request->getSession();
      if (!$session->has('media_drop_session_id')) {
        $session->set('media_drop_session_id', uniqid('session_', TRUE));
      }
      return $session->get('media_drop_session_id');
    }
    return 'user_' . $this->currentUser()->id();
  }

  /**
   * Get media thumbnail.
   */
  protected function getMediaThumbnail($media) {
    $has_real_thumbnail = $media && function_exists('media_album_av_common_has_real_thumbnail')
      ? media_album_av_common_has_real_thumbnail($media)
      : ($media && $media->hasField('thumbnail') && !$media->get('thumbnail')->isEmpty());
    $thumbnail = $has_real_thumbnail ? $media->get('thumbnail')->entity : NULL;
    if ($thumbnail) {
      $uri = $thumbnail->getFileUri();
      $url = ImageStyle::load('medium')->buildUrl($uri);
      return $this->fileUrlGenerator->generateAbsoluteString($url);
    }
    if ($this->isVideoMedia($media)) {
      // Video thumbnail is computed in batch: show the generic video
      // placeholder until the worker has generated the real thumbnail.
      return media_album_av_common_video_placeholder_url();
    }
    return NULL;
  }

  /**
   * Whether a media is a video (video source plugin or video MIME file).
   */
  protected function isVideoMedia($media): bool {
    if (!$media) {
      return FALSE;
    }
    try {
      $source = $media->getSource();
      if ($source->getPluginId() === 'video_file') {
        return TRUE;
      }
      $source_field = $source->getSourceFieldDefinition($media->bundle->entity)->getName();
      if ($source_field !== '' && $media->hasField($source_field)) {
        $file = $media->get($source_field)->entity;
        if ($file && str_starts_with((string) $file->getMimeType(), 'video/')) {
          return TRUE;
        }
      }
    }
    catch (\Throwable $e) {
      // Missing source/plugin: not a video.
    }
    return FALSE;
  }

  /**
   * Trigger notification after all uploads are complete.
   */
  public function triggerNotification($depot_token, Request $request) {
    $depot = $this->loadDepotByToken($depot_token);

    if (!$depot) {
      return new JsonResponse(['error' => $this->t('Depot not found.')], 404);
    }

    $user_name = $request->request->get('user_name');
    $subfolder = $request->request->get('subfolder', '');

    if (empty($user_name)) {
      return new JsonResponse(['error' => $this->t('User name required.')], 400);
    }

    // Get the session ID.
    $session_id = $this->getSessionId();

    // Get all media uploaded by this user in this session/request.
    $safe_user_name = preg_replace('/[^a-z0-9_\-\.]/', '_', strtolower($user_name));
    $query = $this->database->select('media_drop_uploads', 'u')
      ->fields('u')
      ->condition('depot_id', $depot->id)
      ->condition('user_name', $user_name);

    if ($this->currentUser()->isAnonymous()) {
      $query->condition('session_id', $session_id);
    }
    else {
      $query->condition('uid', $this->currentUser()->id());
    }

    // Get uploads from the last minute (to capture recent uploads).
    $query->condition('created', $this->time->getRequestTime() - 60, '>=');

    $uploads = $query->execute()->fetchAll();

    if (!empty($uploads)) {
      $uploaded_files = [];
      foreach ($uploads as $upload) {
        $media = Media::load($upload->media_id);
        if ($media) {
          $uploaded_files[] = [
            'filename' => $media->label(),
            'user_name' => $user_name,
            'media' => $media,
          ];
        }
      }

      // Send a single notification email with all uploaded files.
      if (!empty($uploaded_files)) {
        $this->notificationService->notifyUploadBatch($user_name, $depot, $uploaded_files);
      }
    }

    return new JsonResponse(['success' => TRUE]);
  }

  /**
   * Check if a file already exists with the same size.
   *
   * @param string $destination_uri
   *   The destination URI.
   * @param int $file_size
   *   The file size in bytes.
   *
   * @return array
   *   Array with 'exists' boolean and optional 'path' and 'size'.
   */

  /**
   * Check if a file already exists via AJAX.
   */
  public function checkDuplicate($depot_token, Request $request) {
    $depot = $this->loadDepotByToken($depot_token);

    if (!$depot) {
      return new JsonResponse(['error' => $this->t('Depot not found.')], 404);
    }

    $filename = basename(str_replace('\\', '/', (string) $request->request->get('filename')));
    $file_size = $request->request->get('file_size');
    $user_name = $request->request->get('user_name');
    $subfolder = $request->request->get('subfolder', '');
    $preserve_hierarchy = (bool) $request->request->get('preserve_hierarchy', FALSE);
    $relative_path = $preserve_hierarchy ? (string) $request->request->get('relative_path', '') : '';

    if (empty($filename) || empty($file_size) || empty($user_name)) {
      return new JsonResponse(['error' => $this->t('Missing required parameters.')], 400);
    }

    // Build destination path (same logic as upload), including the optional
    // album context so duplicate detection matches the real upload location.
    $safe_user_name = preg_replace('/[^a-z0-9_\-\.]/', '_', strtolower($user_name));
    $safe_subfolder = $this->getUploadFolderSegments($subfolder, $relative_path) ?: NULL;
    $album_id = $this->getAlbumIdFromRequest($request);
    $destination = $this->resolveUploadDestination($depot, $album_id, $safe_user_name, $safe_subfolder);

    $destination_uri = $destination . '/' . $filename;

    // Check if file exists.
    $duplicate_check = $this->checkDuplicateFile($destination_uri, intval($file_size));

    if ($duplicate_check['exists']) {
      return new JsonResponse([
        'exists' => TRUE,
        'message' => $this->t('This file already exists (same name and size)'),
      ]);
    }

    return new JsonResponse(['exists' => FALSE]);
  }

  /**
   * Recreate directories that may have been deleted.
   *
   * Based on the media_directories taxonomy terms, recreate any directories
   * that are missing from the file system.
   *
   * @param object $depot
   *   The depot object.
   */
  protected function recreateDeletedDirectories($depot) {
    if (!$this->moduleHandler->moduleExists('media_directories')) {
      // Media directories module not enabled.
      return;
    }

    // Get the vocabulary ID from the depot's media_directory field.
    if (empty($depot->media_directory)) {
      // No vocabulary configured for this depot.
      return;
    }

    try {
      $tree = $this->directoryService
        ->getDirectoryTreeFromTermId($depot->media_directory);

      $this->directoryService
        ->ensureDirectoriesExist($tree, $depot->base_directory);
    }
    catch (\RuntimeException $e) {
      $this->messenger->addError(
        $this->t('An error occurred while creating directories.')
      );
    }
  }

  /**
   * Clean up media entities that have been deleted or moved.
   *
   * Remove media entities from the database if their source files no longer
   * exist in the depot's directory structure.
   *
   * @param object $depot
   *   The depot object.
   * @param bool $depot_dir
   *   (optional) If true, check the depot directory itself, not the media location. Default FALSE.
   */
  protected function cleanupMissingMedia($depot, $depot_dir = FALSE) {
    // Get all media associated with this depot.
    $query = $this->database->select('media_drop_uploads', 'u')
      ->fields('u', ['media_id', 'id', 'subfolder', 'user_name', 'processing_status'])
      ->condition('depot_id', $depot->id);

    $uploads = $query->execute()->fetchAll();

    $mediaStorage = $this->entityTypeManager->getStorage('media');
    $deletedCount = 0;

    foreach ($uploads as $upload) {
      // Never purge a media whose deferred processing has not finished
      // (or failed and awaits an operator action): its file may be
      // staged/in-flight and the missing-file verdicts below would be
      // false positives.
      if (in_array($upload->processing_status ?? '', [MediaProcessingService::STATUS_PENDING, MediaProcessingService::STATUS_PROCESSING, MediaProcessingService::STATUS_FAILED], TRUE)) {
        continue;
      }
      $media = $mediaStorage->load($upload->media_id);

      if (!$media) {
        // Media entity doesn't exist, remove from tracking.
        $this->logger->info('Media entity missing for upload ID: ' . $upload->id .
         ' media ID: ' . $upload->media_id);
        $this->database->delete('media_drop_uploads')
          ->condition('id', $upload->id)
          ->execute();
        continue;
      }

      // Get the source file field.
      try {
        $source_field = $media->getSource()->getConfiguration()['source_field'];

        if (!$media->hasField($source_field) || $media->get($source_field)->isEmpty()) {
          // No file attached, delete the media.
          $this->logger->info('Media entity with no file for upload ID: ' . $upload->id .
           ' bundle: ' . $media->bundle() . ' name: ' . $media->label());
          $media->delete();
          $this->database->delete('media_drop_uploads')
            ->condition('id', $upload->id)
            ->execute();
          $deletedCount++;
          continue;
        }

        // Check if the file still exists - regardless of $depot_dir.
        // Always check the actual file URI location, not just the depot directory.
        // This prevents deletion of media that have been added to albums with different paths.
        //
        // file_exists() cannot be trusted for S3-backed schemes (albumav://):
        // the s3fs wrapper answers from its metadata cache, which is never
        // refreshed for objects uploaded directly to the bucket, so valid
        // media would be deleted here on a false negative. Use the
        // authoritative status service when available, and treat an
        // *unknown* status (S3 unreachable) as "keep the media": only ever
        // delete when the file is known to be absent.
        $file_exists = FALSE;
        $status_unknown = FALSE;
        $file_uri = '';
        $field_values = $media->get($source_field)->getValue();

        if (!empty($field_values)) {
          $file_entity = $media->get($source_field)->entity;
          if ($file_entity) {
            $file_uri = $file_entity->getFileUri();
            if ($this->remoteFileStatus !== NULL && $file_uri !== '') {
              $status = $this->remoteFileStatus->getStatus($file_uri);
              if ($status['known']) {
                $file_exists = $status['exists'] === TRUE;
              }
              else {
                $status_unknown = TRUE;
                $this->logger->warning('Could not determine remote status of @uri for upload ID: @id; keeping media @mid', [
                  '@uri' => $file_uri,
                  '@id' => $upload->id,
                  '@mid' => $upload->media_id,
                ]);
              }
            }
            elseif ($file_uri !== '' && file_exists($file_uri)) {
              $file_exists = TRUE;
            }
          }
        }

        // If file doesn't exist (authoritatively), delete the media and
        // tracking record. An unknown status never deletes anything.
        if (!$file_exists && !$status_unknown) {
          $this->logger->info('Deleting media with missing file for upload ID: ' . $upload->id .
           ' bundle: ' . $media->bundle() . ' name: ' . $media->label() . ' uri: ' . $file_uri);
          $media->delete();
          $this->database->delete('media_drop_uploads')
            ->condition('id', $upload->id)
            ->execute();
          $deletedCount++;
        }
      }
      catch (\Exception $e) {
        $this->logger->warning(
          'Error checking media @media_id: @error',
          ['@media_id' => $upload->media_id, '@error' => $e->getMessage()]
              );
      }
    }

    if ($deletedCount > 0) {
      $this->logger->info(
        'Cleaned up @count missing media entries for depot @depot',
        ['@count' => $deletedCount, '@depot' => $depot->id]
      );
    }
  }

  /**
   * Builds the optional folder hierarchy for an upload.
   *
   * The optional dropdown subfolder is used as the first level, then the
   * relative directory of a recursively uploaded folder is appended.
   *
   * @param string|array|null $subfolder
   *   The selected subfolder (or an array of already sanitized segments).
   * @param string $relative_path
   *   The relative path of the uploaded file (e.g. "Day 1/DSC0001.jpg").
   *
   * @return array
   *   The sanitized folder segments, in order.
   */
  protected function getUploadFolderSegments($subfolder, string $relative_path = ''): array {
    return $this->mediaUploadService->getUploadFolderSegments($subfolder, $relative_path);
  }

  /**
   * Sanitizes a folder path into safe path segments.
   *
   * Delegates to MediaUploadService::normalizePathSegments().
   *
   * @param string|array|null $path
   *   A path string or an array of path segments.
   *
   * @return array
   *   The sanitized segments.
   */
  protected function normalizePathSegments($path): array {
    return $this->mediaUploadService->normalizePathSegments($path);
  }

  /**
   * Builds the upload destination from the taxonomy directory tree.
   *
   * Rule: the taxonomy hierarchy IS the directory hierarchy. The depot term
   * is the root, then the user folder, then the optional subfolder hierarchy.
   *
   * @param object $depot
   *   The depot row.
   * @param string $safe_user_name
   *   The sanitized user folder name.
   * @param string|array|null $safe_subfolder
   *   The sanitized subfolder name(s), if any.
   *
   * @return string|null
   *   The destination URI, or NULL when media_directories is unavailable.
   */
  protected function buildTaxonomyDestination($depot, string $safe_user_name, $safe_subfolder = NULL): ?string {
    if (!$this->moduleHandler->moduleExists('media_directories')) {
      return NULL;
    }

    $scheme = \Drupal\Core\StreamWrapper\StreamWrapperManager::getScheme($depot->base_directory) ?: 'public';
    $parts = [];

    $depot_path = $this->directoryService->buildDirectoryPathFromTerm(!empty($depot->media_directory) ? (int) $depot->media_directory : NULL);
    if ($depot_path !== '') {
      $parts[] = $depot_path;
    }
    // A sanitized user name can still be '.' or '..' (dots are allowed by
    // the sanitizer); never let it become a traversal segment.
    if ($safe_user_name === '.' || $safe_user_name === '..') {
      $safe_user_name = '_';
    }
    $parts[] = $safe_user_name;
    foreach ($this->normalizePathSegments($safe_subfolder) as $segment) {
      $parts[] = $segment;
    }

    return $scheme . '://' . implode('/', $parts);
  }

  /**
   * Extracts a positive album id from the current request.
   */
  protected function getAlbumIdFromRequest(?Request $request): ?int {
    if (!$request) {
      return NULL;
    }
    $value = $request->query->get('album_id') ?? $request->request->get('album_id');
    return is_numeric($value) && (int) $value > 0 ? (int) $value : NULL;
  }

  /**
   * Resolves the upload destination, honouring an optional album context.
   *
   * Priority for the storage scheme:
   * 1. album context (per-album field, then global default),
   * 2. depot base_directory scheme.
   *
   * Priority for the directory: the album's preferred directory when set,
   * otherwise the depot's taxonomy directory.
   */
  protected function resolveUploadDestination($depot, ?int $album_id, string $safe_user_name, $safe_subfolder = NULL): string {
    $scheme = NULL;
    $base_path = NULL;

    if ($album_id !== NULL) {
      $policy = $this->albumStorageResolver->resolve($album_id);
      $scheme = $policy['scheme'];
      if (!empty($policy['directory_tid']) && $this->moduleHandler->moduleExists('media_directories')) {
        $base_path = $this->directoryService->buildDirectoryPathFromTerm((int) $policy['directory_tid']);
      }
    }

    if ($base_path === NULL && $this->moduleHandler->moduleExists('media_directories')) {
      $base_path = $this->directoryService->buildDirectoryPathFromTerm(
        !empty($depot->media_directory) ? (int) $depot->media_directory : NULL
      );
    }

    if ($base_path === NULL) {
      // Legacy fallback: keep the depot base directory as the root.
      $base_path = \Drupal\Core\StreamWrapper\StreamWrapperManager::getTarget($depot->base_directory) ?: '';
    }

    if ($scheme === NULL) {
      $scheme = \Drupal\Core\StreamWrapper\StreamWrapperManager::getScheme($depot->base_directory) ?: 'public';
    }

    $parts = [];
    $base_path = trim((string) $base_path, '/');
    if ($base_path !== '') {
      $parts[] = $base_path;
    }
    // A sanitized user name can still be '.' or '..' (dots are allowed by
    // the sanitizer); never let it become a traversal segment.
    if ($safe_user_name === '.' || $safe_user_name === '..') {
      $safe_user_name = '_';
    }
    $parts[] = $safe_user_name;
    foreach ($this->normalizePathSegments($safe_subfolder) as $segment) {
      $parts[] = $segment;
    }

    return $scheme . '://' . implode('/', $parts);
  }

  /**
   *
   */
  protected function checkDuplicateFile($destination_uri, $file_size) {
    return $this->mediaUploadService->checkDuplicateFile((string) $destination_uri, (int) $file_size);
  }

}
