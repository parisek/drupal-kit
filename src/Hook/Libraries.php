<?php

declare(strict_types=1);

namespace Drupal\drupal_kit\Hook;

use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\drupal_kit\Services\ViteManifest;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Points a library's JS asset at the file Vite actually built.
 */
class Libraries {

  public function __construct(
    #[Autowire(service: 'drupal_kit.vite_manifest')]
    protected ViteManifest $viteManifest,
    #[Autowire(service: 'file_url_generator')]
    protected FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Implements hook_library_info_alter().
   *
   * Rewrites a library's JS asset to the content-hashed filename Vite
   * recorded in `.vite/manifest.json`, for libraries that opt in with
   * `vite_entry`. A library without the property, or a build with no
   * manifest, is left exactly as declared.
   *
   * @see \Drupal\drupal_kit\Services\ViteManifest
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    $this->viteManifest->alterLibraries($libraries, $extension);
  }

  /**
   * Implements hook_js_alter().
   *
   * Prints each content-hashed Vite entry without Drupal's query string, so
   * the page and the chunks that import the entry name one URL and the
   * browser runs the entry once.
   *
   * Last among the modules: locale's hook_js_alter() reads Drupal.t() strings
   * from `file` assets only, so it has to see the entry before it becomes
   * `external`. Theme alters still run after this one.
   *
   * @see \Drupal\drupal_kit\Services\ViteManifest::alterJs()
   */
  #[Hook('js_alter', order: Order::Last)]
  public function jsAlter(array &$javascript): void {
    $this->viteManifest->alterJs($javascript, $this->fileUrlGenerator);
  }

}
