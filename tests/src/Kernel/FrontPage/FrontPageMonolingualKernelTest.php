<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\FrontPage;

use Drupal\KernelTests\KernelTestBase;
use Drupal\config_pages\Entity\ConfigPages;
use Drupal\config_pages\Entity\ConfigPagesType;
use Drupal\drupal_kit\Services\FrontPage;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;

/**
 * The front page from a config page on a site without the language module.
 *
 * @group drupal_kit
 */
class FrontPageMonolingualKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['config_pages', 'drupal_kit', 'field', 'filter', 'node', 'system', 'text', 'user'];

  /**
   * The setting and the sitemap follow the field.
   */
  public function testFollowsTheField(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('config_pages');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'user', 'drupal_kit']);
    Role::load('anonymous')?->grantPermission('access content')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $node = Node::create(['type' => 'page', 'title' => 'Picked', 'status' => 1]);
    $node->save();
    $path = '/node/' . $node->id();
    $this->config('system.site')->set('page.front', '/node/99')->save();
    ConfigPagesType::create([
      'id' => 'settings',
      'label' => 'Settings',
      'context' => ['show_warning' => FALSE, 'group' => [], 'fallback' => []],
      'menu' => ['path' => '', 'weight' => 0, 'description' => ''],
      'token' => FALSE,
    ])->save();
    FieldStorageConfig::create([
      'entity_type' => 'config_pages',
      'field_name' => 'field_front',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create(['entity_type' => 'config_pages', 'bundle' => 'settings', 'field_name' => 'field_front'])->save();
    ConfigPages::create(['type' => 'settings', 'context' => serialize([]), 'field_front' => $node])->save();
    $this->config(FrontPage::CONFIG_NAME)->set('config_page_type', 'settings')->set('field', 'field_front')->save();

    $links = ['picked' => ['meta' => ['path' => ltrim($path, '/')]], 'other' => ['meta' => ['path' => 'node/99']]];
    $expected = ['off' => ['/node/99', ['picked']], 'on' => [$path, ['other']]];
    foreach ($expected as $state => [$front, $kept]) {
      $this->config('drupal_kit.feature_flags')->set('front_page_per_language', $state === 'on')->save();
      $this->assertSame($front, \Drupal::config('system.site')->get('page.front'), $state);
      $result = $links;
      \Drupal::moduleHandler()->invoke('drupal_kit', 'simple_sitemap_links_alter', [&$result, new \stdClass()]);
      $this->assertSame($kept, array_keys($result), $state);
    }
  }

}
