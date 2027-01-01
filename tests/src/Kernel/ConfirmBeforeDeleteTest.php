<?php

declare(strict_types=1);

namespace Drupal\Tests\solo_copy_blocks\Kernel;

use Drupal\block\Entity\Block;
use Drupal\Core\Form\FormState;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\KernelTests\KernelTestBase;
use Drupal\solo_copy_blocks\Form\SoloCopyBlocksForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The first submit of the copy form deletes nothing: it asks first.
 *
 * Copying replaces every block of the Solo theme and cannot be undone, so the
 * first click must not do it.
 *
 * @group solo_copy_blocks
 *
 * @license SPDX-License-Identifier: GPL-2.0-or-later
 */
#[Group('solo_copy_blocks')]
#[RunTestsInSeparateProcesses]
class ConfirmBeforeDeleteTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'block',
    'user',
    // Solo's optional blocks carry request_path visibility, which needs it.
    'path_alias',
    // Solo 2 needs Solo Utilities, which needs these.
    'field',
    'filter',
    'text',
    'node',
    'solo_copy_blocks',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    // Solo 1 has no module dependency; Solo 2 cannot be installed without it.
    if ($this->container->get('extension.list.module')->exists('solo_utilities')) {
      $this->installEntitySchema('path_alias');
      $this->container->get('module_installer')->install(['solo_utilities']);
    }
    $this->container->get('theme_installer')->install(['stark', 'solo']);
    foreach (Block::loadMultiple() as $block) {
      $block->delete();
    }
    $this->config('system.theme')->set('default', 'stark')->save();
    foreach (['solo_old' => 'solo', 'solo_other' => 'solo', 'stark_alpha' => 'stark'] as $id => $theme) {
      $this->placeBlock($id, $theme);
    }
  }

  /**
   * One submit of the copy form leaves every Solo block in place.
   */
  public function testFirstSubmitDeletesNoBlock(): void {
    $this->assertSame(['solo_old', 'solo_other'], $this->soloBlocks());

    $confirm = $this->submitStep();

    $this->assertSame(['solo_old', 'solo_other'], $this->soloBlocks(), 'The first submit must not delete or add a Solo block.');
    $this->assertNotEmpty($confirm, 'The first submit must lead to the confirmation step.');
  }

  /**
   * The second step names both counts, and only its submit does the copy.
   */
  public function testConfirmationStepNamesTheCountsAndCopies(): void {
    $confirm = $this->submitStep();
    $this->assertConfirmation($confirm, '2 blocks of the Solo theme will be deleted.', '1 block will be copied from the default theme <em class="placeholder">stark</em>.');
    $this->assertSame(['solo_old', 'solo_other'], $this->soloBlocks(), 'Showing the confirmation must not change a block.');

    $this->submitStep($confirm);
    $this->assertSame(['solo_alpha'], $this->soloBlocks());
  }

  /**
   * A block whose new ID another theme uses is not counted, and not copied.
   */
  public function testIdOfAnotherThemeIsNotCounted(): void {
    $this->container->get('theme_installer')->install(['starterkit_theme']);
    $this->placeBlock('stark_beta', 'stark');
    $this->placeBlock('solo_beta', 'starterkit_theme');

    $confirm = $this->submitStep();
    $this->assertConfirmation($confirm, '2 blocks of the Solo theme will be deleted.', '1 block will be copied from the default theme <em class="placeholder">stark</em>.');
    $this->submitStep($confirm);
    $this->assertSame(['solo_alpha'], $this->soloBlocks());
  }

  /**
   * A change after the confirmation was shown deletes nothing and asks again.
   */
  public function testChangeAfterTheConfirmationAsksAgain(): void {
    $this->container->get('theme_installer')->install(['starterkit_theme']);
    foreach (Block::loadMultiple() as $block) {
      if ($block->getTheme() === 'starterkit_theme') {
        $block->delete();
      }
    }
    foreach (['starterkit_theme_one', 'starterkit_theme_two'] as $id) {
      $this->placeBlock($id, 'starterkit_theme');
    }

    // Another default theme.
    $confirm = $this->submitStep();
    $this->config('system.theme')->set('default', 'starterkit_theme')->save();
    $confirm = $this->submitStep($confirm);
    $this->assertAskedAgain(['solo_old', 'solo_other']);
    $this->assertConfirmation($confirm, '2 blocks of the Solo theme will be deleted.', '2 blocks will be copied from the default theme <em class="placeholder">starterkit_theme</em>.');

    // One more Solo block.
    $this->placeBlock('solo_third', 'solo');
    $confirm = $this->submitStep($confirm);
    $this->assertAskedAgain(['solo_old', 'solo_other', 'solo_third']);
    $this->assertConfirmation($confirm, '3 blocks of the Solo theme will be deleted.', '2 blocks will be copied from the default theme <em class="placeholder">starterkit_theme</em>.');

    // The same number of source blocks, but not the same block.
    Block::load('starterkit_theme_two')->delete();
    $this->placeBlock('starterkit_theme_three', 'starterkit_theme');
    $confirm = $this->submitStep($confirm);
    $this->assertAskedAgain(['solo_old', 'solo_other', 'solo_third']);

    // The same blocks, one with another setting.
    Block::load('solo_third')->setWeight(7)->save();
    $confirm = $this->submitStep($confirm);
    $this->assertAskedAgain(['solo_old', 'solo_other', 'solo_third']);

    // The source theme lost its blocks: refused, and not asked again.
    Block::load('starterkit_theme_one')->delete();
    Block::load('starterkit_theme_three')->delete();
    $this->submitStep($confirm);
    $this->assertSame(['solo_old', 'solo_other', 'solo_third'], $this->soloBlocks());
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('error'));

    // Nothing changed since the last confirmation: the copy runs.
    $this->placeBlock('starterkit_theme_one', 'starterkit_theme');
    $this->submitStep($this->submitStep());
    $this->assertSame(['solo_one'], $this->soloBlocks());
  }

  /**
   * A second request does nothing while a copy is running.
   *
   * This is a double click on the confirm button, or a second administrator.
   */
  public function testSecondRequestDoesNothingDuringCopy(): void {
    // Kernel tests replace the lock service with one that never locks. Each
    // backend object has its own ID, so this one stands for another request.
    $database = $this->container->get('database');
    $this->container->set('lock', new DatabaseLockBackend($database));
    $other_request = new DatabaseLockBackend($database);

    $confirm = $this->submitStep();
    $this->assertNotEmpty($confirm);
    $this->assertTrue($other_request->acquire(SoloCopyBlocksForm::LOCK_NAME), 'The first step leaves no lock behind.');

    // The first step only asks, so it does not wait for another request.
    $messenger = $this->container->get('messenger');
    $this->assertNotEmpty($this->submitStep());
    $this->assertSame([], $this->container->get('messenger')->messagesByType('warning'));

    $this->submitStep($confirm);
    $this->assertSame(['solo_old', 'solo_other'], $this->soloBlocks(), 'Nothing changes while another request copies.');
    $this->assertCount(1, $messenger->messagesByType('warning'));
    $this->assertStringContainsString('a copy is already running', (string) $messenger->messagesByType('warning')[0]);
    $messenger->deleteAll();
    $this->assertFalse($this->container->get('lock')->lockMayBeAvailable(SoloCopyBlocksForm::LOCK_NAME), 'The refused request leaves the lock of the other one alone.');

    // Control: the same confirmation copies once the other request is done.
    $other_request->release(SoloCopyBlocksForm::LOCK_NAME);
    $this->submitStep($confirm);
    $this->assertSame(['solo_alpha'], $this->soloBlocks());
    $this->assertSame([], $messenger->messagesByType('warning'));
    $this->assertTrue($other_request->acquire(SoloCopyBlocksForm::LOCK_NAME), 'The copy leaves no lock behind.');
  }

  /**
   * Control: the copy itself replaces the same blocks.
   */
  public function testCopyReplacesTheBlocks(): void {
    $this->assertSame(['solo_old', 'solo_other'], $this->soloBlocks());
    _solo_copy_blocks_and_config_to_solo_theme('stark', 'solo', 'footer_menu');
    $this->assertSame(['solo_alpha'], $this->soloBlocks());
  }

  /**
   * Submits one step of the form.
   *
   * @param mixed $confirm
   *   What the step before it stored, or NULL for the first step.
   *
   * @return mixed
   *   What this step stored for the next one.
   */
  private function submitStep(mixed $confirm = NULL): mixed {
    $form_state = (new FormState())->set('confirm', $confirm);
    $this->container->get('form_builder')->submitForm(SoloCopyBlocksForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    return $form_state->get('confirm');
  }

  /**
   * Asserts what the confirmation step says.
   */
  private function assertConfirmation(mixed $confirm, string $deleted, string $copied): void {
    $form_state = (new FormState())->set('confirm', $confirm);
    $form = $this->container->get('form_builder')->buildForm(SoloCopyBlocksForm::class, $form_state);
    $this->assertSame($deleted, (string) $form['deleted']['#value']);
    $this->assertSame($copied, (string) $form['copied']['#value']);
    $this->assertStringContainsString('cannot be undone', (string) $form['undo']['#value']);
  }

  /**
   * Asserts that no Solo block changed and that the user was told.
   *
   * @param list<string> $solo_blocks
   *   The IDs of all Solo blocks.
   */
  private function assertAskedAgain(array $solo_blocks): void {
    $this->assertSame($solo_blocks, $this->soloBlocks(), 'A changed copy must not delete or add a Solo block.');
    $messenger = $this->container->get('messenger');
    $this->assertCount(1, $messenger->messagesByType('warning'));
    $this->assertStringContainsString('Nothing was deleted', (string) $messenger->messagesByType('warning')[0]);
    $messenger->deleteAll();
  }

  /**
   * Places a "Powered by Drupal" block in the content region of a theme.
   */
  private function placeBlock(string $id, string $theme): void {
    Block::create([
      'id' => $id,
      'theme' => $theme,
      'region' => 'content',
      'plugin' => 'system_powered_by_block',
    ])->save();
  }

  /**
   * Returns the sorted IDs of Solo's blocks.
   *
   * @return list<string>
   *   The block IDs.
   */
  private function soloBlocks(): array {
    $ids = array_keys($this->container->get('entity_type.manager')
      ->getStorage('block')
      ->loadByProperties(['theme' => 'solo']));
    sort($ids);
    return $ids;
  }

}
