<?php

namespace Drupal\media_drop\Controller;

/**
 * BC subclass: the canonical taxonomy autocomplete implementation now
 * lives in media_album_av_common (shared with the light-table upload
 * form). This class only preserves the media_drop route name and
 * controller reference for existing links/usages.
 */
class TaxonomyAutocompleteController extends \Drupal\media_album_av_common\Controller\TaxonomyAutocompleteController {
}
