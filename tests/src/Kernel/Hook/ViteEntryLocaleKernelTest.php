<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\Hook;

use Drupal\Core\Asset\AttachedAssets;
use Drupal\KernelTests\KernelTestBase;

/**
 * Locale still reads the Drupal.t() strings of a hashed entry.
 *
 * Locale's hook_js_alter() parses only `file` assets. The kit turns the entry
 * into an `external` asset, so it has to run after locale, or new strings in
 * the entry never reach the translation interface.
 *
 * @group drupal_kit
 */
class ViteEntryLocaleKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'drupal_kit',
    'dk_vite_test',
    'file',
    'language',
    'locale',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    $this->installConfig(['language', 'locale']);
  }

  /**
   * The entry is parsed for translatable strings and still printed bare.
   */
  public function testHashedEntryIsParsedByLocale(): void {
    $path = $this->container->get('extension.list.module')->getPath('dk_vite_test') . '/hashed/script.Ab12Cd34.min.js';
    $libraries = ['core/drupal', 'dk_vite_test/hashed'];
    $assets = AttachedAssets::createFromRenderArray(['#attached' => ['library' => $libraries]]);

    [$header, $footer] = $this->container->get('asset.resolver')->getJsAssets($assets, FALSE);

    $this->assertContains($path, $this->container->get('state')->get('system.javascript_parsed', []));
    $source = $this->container->get('locale.storage')->findString(['source' => 'dk vite entry string']);
    $this->assertNotNull($source);

    $entry = ($header + $footer)[$path];
    $this->assertSame('external', $entry['type']);
    $this->assertSame(base_path() . $path, $entry['data']);
  }

}
