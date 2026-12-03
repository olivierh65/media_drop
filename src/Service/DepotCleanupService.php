<?php

namespace Drupal\media_drop\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\file\FileInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Drupal\media_album_av_common\Service\DirectoryService;

/**
 * Cleans up a depot directory, taxonomy terms, media and files.
 *
 * Empty directories and terms can be removed without touching files. Media
 * entities and files are only deleted when this is explicitly requested.
 */
class DepotCleanupService {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The directory service.
   *
   * @var \Drupal\media_album_av_common\Service\DirectoryService
   */
  protected $directoryService;

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The file usage service.
   *
   * @var \Drupal\file\FileUsage\FileUsageInterface
   */
  protected $fileUsage;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * Constructs a DepotCleanupService.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    DirectoryService $directory_service,
    Connection $database,
    FileUsageInterface $file_usage,
    FileSystemInterface $file_system,
    LoggerChannelFactoryInterface $logger_factory,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->directoryService = $directory_service;
    $this->database = $database;
    $this->fileUsage = $file_usage;
    $this->fileSystem = $file_system;
    $this->logger = $logger_factory->get('media_drop');
  }

  /**
   * Scans a depot directory and returns statistics.
   *
   * @param object $depot
   *   The depot row.
   *
   * @return array
   *   An array with keys: exists, files, directories, bytes.
   */
  public function scanDepot($depot): array {
    $result = [
      'exists' => FALSE,
      'files' => 0,
      'directories' => 0,
      'bytes' => 0,
    ];

    $base_directory = $this->getBaseDirectory($depot);
    if (!$this->isScopedBaseDirectory($base_directory) || !is_dir($base_directory)) {
      return $result;
    }

    $result['exists'] = TRUE;
    $this->scanDirectory($base_directory, $result);

    return $result;
  }

  /**
   * Cleans up a depot.
   *
   * Empty directories and terms are only removed when requested. Media and
   * files are only deleted when explicitly requested.
   *
   * @param object $depot
   *   The depot row.
   * @param array $options
   *   Options:
   *   - delete_empty_directories: remove empty folders and terms.
   *     Defaults to TRUE.
   *   - delete_media_files: delete tracked media and their files.
   *
   * @return array
   *   Counts for directories, terms, media_deleted, files_deleted,
   *   files_retained and files_remaining.
   */
  public function cleanupDepot($depot, array $options = []): array {
    $delete_empty_directories = $options['delete_empty_directories'] ?? TRUE;
    $delete_media_files = !empty($options['delete_media_files']);

    $base_directory = $this->getBaseDirectory($depot);
    $scoped = $this->isScopedBaseDirectory($base_directory);

    // Never touch directories or terms used by another depot. The current
    // depot root is preserved anyway, but another depot may be nested inside
    // this one.
    $protected_directories = $this->getOtherDepotBaseDirectories($depot);
    $protected_terms = $this->getOtherDepotTermIds($depot);

    $result = [
      'directories' => 0,
      'terms' => 0,
      'media_deleted' => 0,
      'files_deleted' => 0,
      'files_retained' => 0,
      'files_remaining' => 0,
    ];

    if ($delete_media_files) {
      $deletion = $this->deleteDepotMediaAndFiles(
        $depot,
        $scoped ? $base_directory : NULL,
        $protected_directories
      );
      $result = array_merge($result, $deletion);
    }

    if ($delete_empty_directories && $scoped) {
      $result['directories'] = $this->deleteEmptyDirectories($base_directory, $protected_directories);
      $result['terms'] = $this->deleteEmptyTerms($depot, $base_directory, $protected_terms);
    }

    $scan = $this->scanDepot($depot);
    $result['files_remaining'] = $scan['files'];

    $this->logger->info('Depot @id cleanup: @directories directories, @terms terms, @media media and @files files deleted; @retained files retained; @remaining files remaining.', [
      '@id' => $depot->id,
      '@directories' => $result['directories'],
      '@terms' => $result['terms'],
      '@media' => $result['media_deleted'],
      '@files' => $result['files_deleted'],
      '@retained' => $result['files_retained'],
      '@remaining' => $result['files_remaining'],
    ]);

    return $result;
  }

  /**
   * Counts media tracked for a depot.
   */
  public function countDepotMedia($depot): int {
    return count($this->getDepotMediaIds($depot));
  }

  /**
   * Returns the media IDs tracked for a depot.
   */
  protected function getDepotMediaIds($depot): array {
    $ids = $this->database->select('media_drop_uploads', 'u')
      ->fields('u', ['media_id'])
      ->condition('depot_id', $depot->id)
      ->execute()
      ->fetchCol();

    $ids = array_map('intval', $ids);
    return array_values(array_unique(array_filter($ids)));
  }

  /**
   * Deletes all media tracked by a depot and their files.
   *
   * Files still used by another entity are kept, even when they are located
   * inside the depot directory.
   *
   * @param object $depot
   *   The depot row.
   * @param string|null $base_directory
   *   The scoped depot directory, or NULL when it must not be walked.
   * @param array $protected_directories
   *   Directory subtrees that must not be modified.
   *
   * @return array
   *   Counts for media_deleted, files_deleted and files_retained.
   */
  protected function deleteDepotMediaAndFiles($depot, ?string $base_directory, array $protected_directories): array {
    $result = [
      'media_deleted' => 0,
      'files_deleted' => 0,
      'files_retained' => 0,
    ];

    $media_ids = $this->getDepotMediaIds($depot);
    $file_ids = [];
    $processed_media_ids = [];
    $media_storage = $this->entityTypeManager->getStorage('media');

    foreach ($media_ids as $media_id) {
      $media = $media_storage->load($media_id);

      // Remove stale tracking rows for media that no longer exist.
      if (!$media) {
        $processed_media_ids[] = $media_id;
        continue;
      }

      foreach ($this->getMediaFileIds($media) as $file_id) {
        $file_ids[$file_id] = $file_id;
      }

      try {
        $media->delete();
        $processed_media_ids[] = $media_id;
        $result['media_deleted']++;
        $this->logger->info('Deleted media @media from depot @depot.', [
          '@media' => $media_id,
          '@depot' => $depot->id,
        ]);
      }
      catch (\Exception $e) {
        $this->logger->error('Could not delete media @media from depot @depot: @error', [
          '@media' => $media_id,
          '@depot' => $depot->id,
          '@error' => $e->getMessage(),
        ]);
      }
    }

    if (!empty($processed_media_ids)) {
      $this->database->delete('media_drop_uploads')
        ->condition('depot_id', $depot->id)
        ->condition('media_id', $processed_media_ids, 'IN')
        ->execute();
    }

    if ($base_directory !== NULL) {
      foreach ($this->getFileIdsUnderBaseDirectory($base_directory) as $file_id) {
        $file_ids[$file_id] = $file_id;
      }
    }

    $file_result = $this->deleteFileEntities($file_ids);
    $result['files_deleted'] += $file_result['deleted'];
    $result['files_retained'] += $file_result['retained'];

    if ($base_directory !== NULL) {
      $orphans = $this->deleteFilesInDirectory(
        $base_directory,
        $protected_directories,
        $file_result['retained_uris']
      );
      $result['files_deleted'] += $orphans['deleted'];
      $result['files_retained'] += $orphans['retained'];
    }

    return $result;
  }

  /**
   * Returns the source file IDs referenced by a media entity.
   *
   * Only the media source field is used. Auxiliary fields such as thumbnails
   * can reference shared files (for example the generic media icon) that must
   * not be deleted with the media.
   */
  protected function getMediaFileIds($media): array {
    $file_ids = [];

    try {
      $source_field = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
    }
    catch (\Exception $e) {
      $source_field = NULL;
    }

    if (!$source_field || !$media->hasField($source_field)) {
      return [];
    }

    foreach ($media->get($source_field) as $item) {
      $file = $item->entity;
      if ($file instanceof FileInterface) {
        $file_ids[(int) $file->id()] = (int) $file->id();
      }
    }

    return array_values($file_ids);
  }

  /**
   * Returns file entities stored under a depot directory.
   *
   * @return array
   *   An array of file IDs.
   */
  protected function getFileIdsUnderBaseDirectory(string $base_directory): array {
    $base_directory = rtrim($base_directory, '/');
    $like = $this->database->escapeLike($base_directory) . '/%';

    $ids = $this->database->select('file_managed', 'f')
      ->fields('f', ['fid'])
      ->condition('uri', $like, 'LIKE')
      ->execute()
      ->fetchCol();

    return array_values(array_unique(array_map('intval', $ids)));
  }

  /**
   * Deletes file entities that are no longer used anywhere.
   *
   * @param array $file_ids
   *   The file IDs to inspect.
   *
   * @return array
   *   Counts for deleted and retained files, plus retained/deleted URI maps.
   */
  protected function deleteFileEntities(array $file_ids): array {
    $result = [
      'deleted' => 0,
      'retained' => 0,
      'deleted_uris' => [],
      'retained_uris' => [],
    ];

    if (empty($file_ids)) {
      return $result;
    }

    $file_storage = $this->entityTypeManager->getStorage('file');
    $files = $file_storage->loadMultiple($file_ids);

    foreach ($files as $file) {
      $uri = $file->getFileUri();

      try {
        if (!empty($this->fileUsage->listUsage($file))) {
          $result['retained']++;
          $result['retained_uris'][$uri] = $uri;
          continue;
        }

        $file->delete();
        $result['deleted']++;
        $result['deleted_uris'][$uri] = $uri;
        $this->logger->info('Deleted file @fid (@uri) during depot cleanup.', [
          '@fid' => $file->id(),
          '@uri' => $uri,
        ]);
      }
      catch (\Exception $e) {
        $result['retained']++;
        $result['retained_uris'][$uri] = $uri;
        $this->logger->error('Could not delete file @fid (@uri): @error', [
          '@fid' => $file->id(),
          '@uri' => $uri,
          '@error' => $e->getMessage(),
        ]);
      }
    }

    return $result;
  }

  /**
   * Deletes files left in a directory tree after file entity cleanup.
   *
   * @param string $directory
   *   The directory URI.
   * @param array $protected_directories
   *   Directory subtrees that must not be modified.
   * @param array $retained_uris
   *   File URIs that must be kept because they are still used elsewhere.
   *
   * @return array
   *   Counts for deleted and retained files.
   */
  protected function deleteFilesInDirectory(string $directory, array $protected_directories, array $retained_uris): array {
    $result = [
      'deleted' => 0,
      'retained' => 0,
    ];

    $items = @scandir($directory);
    if ($items === FALSE) {
      return $result;
    }

    foreach ($items as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }

      $path = rtrim($directory, '/') . '/' . $item;
      if (is_link($path)) {
        continue;
      }

      if (is_dir($path)) {
        if ($this->isProtectedPath($path, $protected_directories)) {
          continue;
        }

        $sub = $this->deleteFilesInDirectory($path, $protected_directories, $retained_uris);
        $result['deleted'] += $sub['deleted'];
        $result['retained'] += $sub['retained'];
        continue;
      }

      // Already counted as retained when the file entity was inspected.
      if (isset($retained_uris[$path])) {
        continue;
      }

      try {
        if ($this->fileSystem->delete($path)) {
          $result['deleted']++;
        }
        else {
          $result['retained']++;
        }
      }
      catch (\Exception $e) {
        $result['retained']++;
        $this->logger->error('Could not delete leftover file @uri: @error', [
          '@uri' => $path,
          '@error' => $e->getMessage(),
        ]);
      }
    }

    return $result;
  }

  /**
   * Recursively deletes empty subdirectories, preserving the given root.
   *
   * @param string $base_directory
   *   The root directory URI (e.g. public://depots/event).
   * @param array $protected_directories
   *   Directory URIs that must not be modified (e.g. other depots).
   *
   * @return int
   *   The number of deleted directories.
   */
  public function deleteEmptyDirectories(string $base_directory, array $protected_directories = []): int {
    $base_directory = rtrim($base_directory, '/');
    if (!$this->isScopedBaseDirectory($base_directory) || !is_dir($base_directory)) {
      return 0;
    }

    return $this->deleteEmptySubdirectories($base_directory, $protected_directories);
  }

  /**
   * Recursively deletes empty children of a directory.
   *
   * @param string $directory
   *   The parent directory URI.
   * @param array $protected_directories
   *   Directory URIs that must not be modified.
   *
   * @return int
   *   The number of deleted directories.
   */
  protected function deleteEmptySubdirectories(string $directory, array $protected_directories): int {
    $deleted = 0;
    $items = @scandir($directory);
    if ($items === FALSE) {
      return 0;
    }

    foreach ($items as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }

      $path = $directory . '/' . $item;
      if (!is_dir($path) || is_link($path)) {
        continue;
      }

      // Leave another depot's directory subtree untouched.
      if ($this->isProtectedPath($path, $protected_directories)) {
        continue;
      }

      // Clean children first so that a parent becomes empty after its
      // descendants have been removed.
      $deleted += $this->deleteEmptySubdirectories($path, $protected_directories);

      $remaining = @scandir($path);
      if ($remaining === FALSE) {
        continue;
      }
      $remaining = array_values(array_diff($remaining, ['.', '..']));

      if (empty($remaining) && @rmdir($path)) {
        $deleted++;
        $this->logger->debug('Removed empty directory @dir.', ['@dir' => $path]);
      }
    }

    return $deleted;
  }

  /**
   * Deletes empty taxonomy terms below a depot root term.
   *
   * A term is considered empty when no media references it and it has no
   * remaining children. If a corresponding physical directory still contains
   * files, the term is kept so the directories remain reachable.
   *
   * @param object $depot
   *   The depot row.
   * @param string $base_directory
   *   The depot base directory URI.
   * @param array $protected_tids
   *   Term IDs that must not be deleted (e.g. other depots).
   *
   * @return int
   *   The number of deleted terms.
   */
  public function deleteEmptyTerms($depot, string $base_directory, array $protected_tids = []): int {
    if (empty($depot->media_directory)) {
      return 0;
    }

    $term_storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $root = $term_storage->load($depot->media_directory);
    if (!$root) {
      return 0;
    }

    $vocabulary_id = $root->bundle();
    $tree = $term_storage->loadTree($vocabulary_id, $root->id(), NULL, TRUE);
    if (empty($tree)) {
      return 0;
    }

    // Process deepest terms first so that parents can become empty.
    usort($tree, static fn($a, $b) => $b->depth <=> $a->depth);

    $deleted = 0;
    foreach ($tree as $term_data) {
      $term = $term_storage->load($term_data->id());
      if (!$term) {
        continue;
      }

      // Leave another depot's term subtree untouched.
      if (in_array((int) $term->id(), $protected_tids, TRUE)) {
        continue;
      }

      // Keep terms that still have children.
      $child_count = $term_storage->getQuery()
        ->condition('vid', $vocabulary_id)
        ->condition('parent', $term->id())
        ->accessCheck(FALSE)
        ->count()
        ->execute();
      if ((int) $child_count > 0) {
        continue;
      }

      // Keep terms still referenced by media.
      $media_count = $this->entityTypeManager
        ->getStorage('media')
        ->getQuery()
        ->condition('directory', $term->id())
        ->accessCheck(FALSE)
        ->count()
        ->execute();
      if ((int) $media_count > 0) {
        continue;
      }

      // Keep terms whose physical directory still contains files.
      if ($this->termDirectoryHasFiles($term->id(), $base_directory)) {
        continue;
      }

      $term->delete();
      $deleted++;
      $this->logger->debug('Removed empty term @tid (@name).', [
        '@tid' => $term->id(),
        '@name' => $term->getName(),
      ]);
    }

    return $deleted;
  }

  /**
   * Checks whether the physical directory of a term contains files.
   */
  protected function termDirectoryHasFiles($term_id, string $base_directory): bool {
    $scheme = StreamWrapperManager::getScheme($base_directory) ?: 'public';
    $term_path = $this->directoryService->buildDirectoryPathFromTerm($term_id);
    if ($term_path === '') {
      return FALSE;
    }

    $directory = $scheme . '://' . $term_path;
    if (!is_dir($directory)) {
      return FALSE;
    }

    $items = @scandir($directory);
    if ($items === FALSE) {
      return FALSE;
    }

    foreach ($items as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }
      $path = $directory . '/' . $item;
      if (is_dir($path)) {
        if ($this->directoryHasFiles($path)) {
          return TRUE;
        }
      }
      else {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Recursively checks whether a directory contains at least one file.
   */
  protected function directoryHasFiles(string $directory): bool {
    $items = @scandir($directory);
    if ($items === FALSE) {
      return FALSE;
    }

    foreach ($items as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }
      $path = $directory . '/' . $item;
      if (is_dir($path)) {
        if ($this->directoryHasFiles($path)) {
          return TRUE;
        }
      }
      else {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Recursively counts files, directories and bytes.
   */
  protected function scanDirectory(string $directory, array &$result): void {
    $items = @scandir($directory);
    if ($items === FALSE) {
      return;
    }

    foreach ($items as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }

      $path = $directory . '/' . $item;
      if (is_dir($path)) {
        $result['directories']++;
        $this->scanDirectory($path, $result);
      }
      else {
        $result['files']++;
        $result['bytes'] += (int) @filesize($path);
      }
    }
  }

  /**
   * Returns the base directories of all other depots.
   */
  protected function getOtherDepotBaseDirectories($depot): array {
    $paths = $this->database->select('media_drop_depots', 'd')
      ->fields('d', ['base_directory'])
      ->condition('id', $depot->id, '<>')
      ->execute()
      ->fetchCol();

    $protected = [];
    foreach ($paths as $path) {
      $path = rtrim((string) $path, '/');
      if ($path !== '' && $this->isScopedBaseDirectory($path)) {
        $protected[] = $path;
      }
    }

    return array_values(array_unique($protected));
  }

  /**
   * Returns the term subtrees used as directories by other depots.
   */
  protected function getOtherDepotTermIds($depot): array {
    $tids = $this->database->select('media_drop_depots', 'd')
      ->fields('d', ['media_directory'])
      ->condition('id', $depot->id, '<>')
      ->isNotNull('media_directory')
      ->execute()
      ->fetchCol();

    $protected = [];
    $term_storage = $this->entityTypeManager->getStorage('taxonomy_term');

    foreach ($tids as $tid) {
      $tid = (int) $tid;
      if ($tid <= 0) {
        continue;
      }

      $root = $term_storage->load($tid);
      if (!$root) {
        continue;
      }

      $protected[] = $tid;

      $tree = $term_storage->loadTree($root->bundle(), $tid, NULL, TRUE);
      foreach ($tree as $term) {
        $protected[] = (int) $term->id();
      }
    }

    return array_values(array_unique($protected));
  }

  /**
   * Checks whether a path belongs to a protected directory subtree.
   */
  protected function isProtectedPath(string $path, array $protected_directories): bool {
    $path = rtrim($path, '/');

    foreach ($protected_directories as $protected_path) {
      $protected_path = rtrim((string) $protected_path, '/');
      if ($protected_path === '') {
        continue;
      }

      if ($path === $protected_path || str_starts_with($path . '/', $protected_path . '/')) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Returns the normalized base directory of a depot.
   */
  protected function getBaseDirectory($depot): string {
    return rtrim((string) ($depot->base_directory ?? ''), '/');
  }

  /**
   * Checks that a depot directory points to a scoped subdirectory.
   *
   * A depot configured at the root of a stream wrapper (e.g. "public://")
   * must never trigger a recursive cleanup.
   */
  protected function isScopedBaseDirectory(string $base_directory): bool {
    if ($base_directory === '') {
      return FALSE;
    }

    $target = StreamWrapperManager::getTarget($base_directory);
    return $target !== NULL && trim($target, '/') !== '';
  }

}
