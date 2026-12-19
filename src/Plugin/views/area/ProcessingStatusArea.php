<?php

namespace Drupal\media_drop\Plugin\views\area;

use Drupal\Core\Form\FormBuilderInterface;
use Drupal\views\Plugin\views\area\AreaPluginBase;
use Drupal\media_drop\Form\RunProcessingForm;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Permanent deferred-processing status header for the Manage view.
 *
 * Rendered in the view header (not by the manage controller) so it is
 * always present on /admin/config/media/media-drop/manage, whatever the
 * directory listing or entry route, and refreshed with the view.
 *
 * @ViewsArea("media_drop_processing_status")
 */
class ProcessingStatusArea extends AreaPluginBase {

  /**
   * The form builder.
   *
   * @var \Drupal\Core\Form\FormBuilderInterface
   */
  protected $formBuilder;

  public function __construct(array $configuration, $plugin_id, $plugin_definition, FormBuilderInterface $form_builder) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->formBuilder = $form_builder;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('form_builder'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function render($empty = FALSE) {
    if (!\Drupal::hasService('media_album_av_common.media_processing')) {
      return [];
    }
    $service = \Drupal::service('media_album_av_common.media_processing');
    $counts = $service->countByStatus();
    $queue_count = $service->getQueueCount();
    $pending = (int) ($counts['pending'] ?? 0);
    $processing = (int) ($counts['processing'] ?? 0);
    $failed = (int) ($counts['failed'] ?? 0);
    $waiting = $pending + $failed;

    $text = $this->t('Traitement différé des médias : @pending en attente, @processing en cours, @failed en échec.', [
      '@pending' => $pending,
      '@processing' => $processing,
      '@failed' => $failed,
    ]);
    if ($processing > 0) {
      $text .= ' ' . $this->t('Un traitement est déjà en cours.');
    }
    elseif ($waiting === 0 && $queue_count === 0) {
      $text .= ' ' . $this->t('Aucun média en attente.');
    }
    if ($queue_count > 0) {
      $text .= ' ' . \Drupal::translation()->formatPlural($queue_count, '1 élément en file d’attente.', '@count éléments en file d’attente.');
    }

    $form = $this->formBuilder->getForm(RunProcessingForm::class);
    // Enable the button as soon as there is queue work, even when the
    // per-media status counters read 0 (stale queue entries, failed flag
    // reset pending...). Disabled only while a worker is already busy or
    // when both the queue and the status counters are empty.
    $form['actions']['submit']['#disabled'] = $processing > 0 || ($waiting === 0 && $queue_count === 0);

    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['media-drop-processing-status'],
        'data-processing-token' => \Drupal::service('csrf_token')->get('media_drop_run_processing_ajax'),
        'data-processing-ajax-url' => \Drupal\Core\Url::fromRoute('media_drop.ajax_run_processing')->toString(),
        'data-processing-status-url' => \Drupal\Core\Url::fromRoute('media_drop.ajax_processing_status')->toString(),
      ],
      '#attached' => ['library' => ['media_drop/processing_status']],
      'text' => ['#markup' => '<p class="media-drop-processing-text">' . $text . '</p>'],
      'form' => $form,
      'result' => ['#markup' => '<p class="media-drop-processing-result" aria-live="polite"></p>'],
    ];
  }

}
