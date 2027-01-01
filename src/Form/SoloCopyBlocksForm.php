<?php

namespace Drupal\solo_copy_blocks\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * SoloMoveBlocsForm Class.
 */
class SoloCopyBlocksForm extends FormBase {

  /**
   * The lock that lets only one request compare and copy the blocks.
   */
  public const LOCK_NAME = 'solo_copy_blocks_copy';

  /**
   * How long the lock holds, in seconds, as long as core's lock for cron.
   *
   * It is released when the copy ends or fails. This limit only matters when
   * the server stops the request without letting PHP clean up.
   */
  protected const LOCK_TIMEOUT = 900.0;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The lock service.
   *
   * @var \Drupal\Core\Lock\LockBackendInterface
   */
  protected LockBackendInterface $lock;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->entityTypeManager = $container->get('entity_type.manager');
    $form->lock = $container->get('lock');
    return $form;
  }

  /**
   * Return FormId.
   */
  public function getFormId(): string {
    return 'solo_copy_blocks_form';
  }

  /**
   * Build Form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'solo_copy_blocks/brand';
    // Stops the second request of a double click in the browser.
    $form['#attached']['library'][] = 'core/drupal.form';
    $form['band'] = [
      '#type' => 'html_tag',
      '#tag' => 'header',
      '#attributes' => ['class' => ['solo-copy-blocks-band']],
      '#weight' => -100,
      'logo' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#attributes' => ['class' => ['solo-copy-blocks-band__logo'], 'aria-hidden' => 'true'],
      ],
      'text' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['solo-copy-blocks-band__text']],
        'name' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('Solo Copy Blocks'),
          '#attributes' => ['class' => ['solo-copy-blocks-band__name']],
        ],
        'purpose' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('Copies the blocks of the default theme into the Solo theme.'),
          '#attributes' => ['class' => ['solo-copy-blocks-band__purpose']],
        ],
      ],
    ];

    if ($copy = $form_state->get('confirm')) {
      return $this->buildConfirmStep($form, $copy);
    }

    $form['description'] = [
      '#markup' => $this->t('Use this form to copy blocks from the default theme to the solo theme. All blocks currently placed in the solo theme are deleted and replaced by the copies. Nothing is deleted when the default theme is the solo theme itself, or when it has no blocks.'),
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Copy Blocks'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * Adds the second step, which says what the copy deletes and creates.
   *
   * @param array<string, mixed> $form
   *   The form with its header.
   * @param array{source: string, deleted: int, copied: int, blocks: string} $copy
   *   The copy to confirm, from ::describeCopy().
   *
   * @return array<string, mixed>
   *   The confirmation step.
   */
  protected function buildConfirmStep(array $form, array $copy): array {
    $form['#title'] = $this->t('Replace all blocks of the Solo theme?');
    $form['deleted'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->formatPlural($copy['deleted'], '1 block of the Solo theme will be deleted.', '@count blocks of the Solo theme will be deleted.'),
    ];
    $form['copied'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->formatPlural($copy['copied'], '1 block will be copied from the default theme %source.', '@count blocks will be copied from the default theme %source.', ['%source' => $copy['source']]),
    ];
    $form['undo'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('This action cannot be undone.'),
    ];
    $form['actions'] = [
      '#type' => 'actions',
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Delete and copy blocks'),
        '#button_type' => 'primary',
      ],
      'cancel' => [
        '#type' => 'link',
        '#title' => $this->t('Cancel'),
        '#url' => Url::fromRoute('solo_copy_blocks.admin_form'),
        '#attributes' => ['class' => ['button']],
      ],
    ];

    return $form;
  }

  /**
   * Describes what a copy would do now.
   *
   * @return array{source: string, deleted: int, copied: int, blocks: string}
   *   The source theme, the number of deleted and copied blocks, and a hash of
   *   all blocks of both themes. The copy the user confirmed is compared with
   *   it before anything is deleted.
   */
  protected function describeCopy(): array {
    // The default theme is the source theme.
    $source = (string) $this->config('system.theme')->get('default');
    $storage = $this->entityTypeManager->getStorage('block');
    $solo_blocks = $storage->loadByProperties(['theme' => 'solo']);
    $source_blocks = $storage->loadByProperties(['theme' => $source]);
    $settings = array_map(static fn ($block): array => $block->toArray(), $solo_blocks + $source_blocks);
    ksort($settings);
    // Two source blocks can map to one new ID, and only the first is copied. A
    // new ID that another theme already uses is not copied either.
    $new_ids = array_unique(array_map(
      static fn ($id): string => _solo_copy_blocks_new_id((string) $id, $source, 'solo'),
      array_keys($source_blocks),
    ));
    $used = array_diff_key($storage->loadMultiple($new_ids), $solo_blocks);

    return [
      'source' => $source,
      'deleted' => count($solo_blocks),
      'copied' => count($new_ids) - count($used),
      'blocks' => hash('sha256', serialize($settings)),
    ];
  }

  /**
   * Submit the Form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // The first step only asks.
    if (!$form_state->get('confirm')) {
      $this->askOrCopy($form_state);
      return;
    }
    // Two copies at once would delete blocks the other one has just made. The
    // lock is taken before the comparison, so what is compared is what is
    // copied.
    if (!$this->lock->acquire(static::LOCK_NAME, static::LOCK_TIMEOUT)) {
      $this->messenger()->addWarning($this->t('Nothing was changed by this request: a copy is already running. Wait until it has finished, then check the blocks of the Solo theme.'));
      return;
    }
    try {
      $this->askOrCopy($form_state);
    }
    finally {
      $this->lock->release(static::LOCK_NAME);
    }
  }

  /**
   * Asks for a confirmation, or copies when the confirmed copy is unchanged.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the submitted form.
   */
  protected function askOrCopy(FormStateInterface $form_state): void {
    $copy = $this->describeCopy();
    $confirmed = $form_state->get('confirm');
    if ($confirmed === $copy) {
      _solo_copy_blocks_and_config_to_solo_theme($copy['source'], 'solo', 'footer_menu');
      return;
    }

    // The first submit only asks. A confirmed copy that is no longer the same
    // deletes nothing and asks again. A copy that would be refused never asks.
    if (_solo_copy_blocks_can_copy($copy['source'], 'solo')) {
      if ($confirmed) {
        $this->messenger()->addWarning($this->t('Nothing was deleted or copied: the default theme or the blocks changed after this page was opened. Check the new numbers and confirm again.'));
      }
      $form_state->set('confirm', $copy)->setRebuild();
    }
  }

}
