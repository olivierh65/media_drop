<?php

namespace Drupal\media_drop\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\media_album_av_common\Service\MediaProcessingService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Manual launch of the deferred media-processing queue.
 *
 * Cron/Drush remain the normal paths for the media_album_av_media_processing
 * queue; this button exists for operators when no worker is running. It
 * runs the real queue worker like `drush queue:run` (pending/failed medias
 * are enqueued first when the queue is empty), instead of processing
 * medias synchronously behind the queue's back.
 */
class RunProcessingForm extends FormBase {

  /**
   * The deferred-processing service.
   *
   * @var \Drupal\media_album_av_common\Service\MediaProcessingService|null
   */
  protected $mediaProcessingService;

  public function __construct(?MediaProcessingService $media_processing_service = NULL) {
    $this->mediaProcessingService = $media_processing_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->has('media_album_av_common.media_processing') ? $container->get('media_album_av_common.media_processing') : NULL,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_drop_run_processing';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    // This form is embedded in the Manage page but must submit to its
    // own route (not the current page URL).
    $form['#action'] = Url::fromRoute('media_drop.run_processing')->toString();
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Lancer le traitement'),
      '#attributes' => ['class' => ['button--primary']],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    if (!$this->currentUser()->hasPermission('manage media')) {
      $form_state->setErrorByName('', $this->t('You do not have permission to run media processing.'));
    }
    if ($this->mediaProcessingService === NULL) {
      $form_state->setErrorByName('', $this->t('Deferred media processing is not available.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // Drain the real queue through its worker (same semantics as
    // `drush queue:run media_album_av_media_processing`), bounded for a
    // web request. This is the no-JS fallback; the Manage header intercepts
    // the submit and calls the AJAX endpoint with the same semantics.
    $result = $this->mediaProcessingService->runManualProcessing(25, 50);
    if ($result['processed'] > 0 || $result['failed'] > 0) {
      $this->messenger()->addStatus($this->t('@processed élément(s) de file traité(s), @failed en échec.', [
        '@processed' => $result['processed'],
        '@failed' => $result['failed'],
      ]));
    }
    if ($result['remaining'] > 0) {
      $this->messenger()->addWarning($this->t('@count élément(s) restant(s) dans la file d’attente : relancez le traitement ou attendez le cron.', ['@count' => $result['remaining']]));
    }
    if ($result['processed'] === 0 && $result['failed'] === 0 && $result['remaining'] === 0) {
      $this->messenger()->addWarning($this->t('Aucun élément en file d’attente à traiter.'));
    }
    $form_state->setRedirectUrl(Url::fromRoute('media_drop.manage_media'));
  }

}
