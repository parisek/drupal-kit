<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\PostUpdate;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the update that brings the resizer settings to an existing site.
 */
#[Group('drupal_kit')]
#[RunTestsInSeparateProcesses]
class ResizerPostUpdateKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_kit', 'system'];

  /**
   * The update installs the same empty setting as a fresh install.
   */
  public function testUpdateInstallsTheEmptySetting(): void {
    $this->runUpdate();

    $this->assertSame(['srcset' => []], $this->config('drupal_kit.resizer')->getRawData());
  }

  /**
   * The update keeps the factors of the site.
   */
  public function testUpdateKeepsTheFactorsOfTheSite(): void {
    $this->config('drupal_kit.resizer')->set('srcset', [0.5, 2])->save();

    $this->runUpdate();

    $this->assertEquals([0.5, 2], $this->config('drupal_kit.resizer')->get('srcset'));
  }

  /**
   * Runs the update function.
   */
  protected function runUpdate(): void {
    $module_path = $this->container->get('extension.list.module')->getPath('drupal_kit');
    require_once $this->root . '/' . $module_path . '/drupal_kit.post_update.php';
    drupal_kit_post_update_resizer_settings();
  }

}
