<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\PostUpdate;

use Drupal\KernelTests\KernelTestBase;

/**
 * Tests the update that brings the front page feature to an existing site.
 *
 * Like MenuLocationsPostUpdateKernelTest, setUp() does not install the
 * module's config: an existing site has the module enabled and none of the
 * objects this feature adds.
 *
 * @group drupal_kit
 */
class FrontPagePostUpdateKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_kit', 'system'];

  /**
   * The update declares the flag off and installs the empty settings.
   */
  public function testUpdateDeclaresTheFlagOffAndInstallsTheSettings(): void {
    $this->requirePostUpdateFile();
    drupal_kit_post_update_feature_flag_front_page_per_language();

    $this->assertFalse($this->config('drupal_kit.feature_flags')->get('front_page_per_language'));
    $this->assertSame(['config_page_type' => '', 'field' => ''], $this->config('drupal_kit.front_page')->getRawData());
  }

  /**
   * The update keeps what a site already chose.
   */
  public function testUpdateKeepsTheValuesTheSiteChose(): void {
    $this->config('drupal_kit.feature_flags')->set('front_page_per_language', TRUE)->save();
    $this->config('drupal_kit.front_page')->set('config_page_type', 'settings')->set('field', 'field_front')->save();

    $this->requirePostUpdateFile();
    drupal_kit_post_update_feature_flag_front_page_per_language();

    $this->assertTrue($this->config('drupal_kit.feature_flags')->get('front_page_per_language'));
    $this->assertSame('settings', $this->config('drupal_kit.front_page')->get('config_page_type'));
  }

  /**
   * Loads drupal_kit.post_update.php, the way drush's own updater does.
   */
  protected function requirePostUpdateFile(): void {
    $module_path = $this->container->get('extension.list.module')->getPath('drupal_kit');
    require_once $this->root . '/' . $module_path . '/drupal_kit.post_update.php';
  }

}
