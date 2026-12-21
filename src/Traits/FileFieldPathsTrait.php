<?php

namespace Drupal\media_drop\Traits;

/**
 * Shared helper around the filefield_paths third-party settings.
 *
 * Expects the using class to expose an $entityTypeManager property.
 */
trait FileFieldPathsTrait {

  /**
   * Check if a media type has filefield_paths enabled on its file field.
   *
   * @param string|null $media_type_id
   *   The media type ID.
   *
   * @return bool
   *   TRUE if filefield_paths is enabled.
   */
  protected function hasFileFieldPathsEnabled($media_type_id) {
    if (empty($media_type_id)) {
      return FALSE;
    }

    $media_type = $this->entityTypeManager->getStorage('media_type')->load($media_type_id);
    if (!$media_type) {
      return FALSE;
    }

    $source_field = $media_type->getSource()->getConfiguration()['source_field'] ?? NULL;
    if (!$source_field) {
      return FALSE;
    }

    $field_configs = $this->entityTypeManager->getStorage('field_config')
      ->loadByProperties([
        'entity_type' => 'media',
        'bundle' => $media_type_id,
        'field_name' => $source_field,
      ]);

    foreach ($field_configs as $field_config) {
      $settings = $field_config->getThirdPartySettings('filefield_paths');
      if (!empty($settings) && !empty($settings['enabled'])) {
        return TRUE;
      }
    }

    return FALSE;
  }

}
