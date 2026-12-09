<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\Hook;

use Drupal\Core\Asset\AttachedAssets;
use Drupal\KernelTests\KernelTestBase;
use Drupal\system\Controller\JsAssetController;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * The script tag a Vite entry gets, through core's own asset pipeline.
 *
 * Rendered through asset.resolver and asset.js.collection_renderer, with
 * aggregation off and on, because the two take different paths through core:
 * a fix that only drops the query in the renderer passes the first and breaks
 * the second.
 *
 * @group drupal_kit
 */
class ViteEntryScriptKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_kit', 'dk_vite_test', 'system', 'user'];

  /**
   * Path of the fixture module, relative to the Drupal root.
   */
  private string $path;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->path = $this->container->get('extension.list.module')->getPath('dk_vite_test');
  }

  /**
   * The script elements one library renders to, in page order.
   *
   * @return array<int, array<string, mixed>>
   *   The attributes of each element that has a src.
   */
  private function scripts(string $library, bool $optimize): array {
    $assets = AttachedAssets::createFromRenderArray(['#attached' => ['library' => ['dk_vite_test/' . $library]]]);
    [$header, $footer] = $this->container->get('asset.resolver')->getJsAssets($assets, $optimize);
    $elements = $this->container->get('asset.js.collection_renderer')->render(array_merge($header, $footer));

    $scripts = [];
    foreach ($elements as $element) {
      if (isset($element['#attributes']['src'])) {
        $scripts[] = $element['#attributes'];
      }
    }
    return $scripts;
  }

  /**
   * The URL core prints for a file in the fixture module.
   */
  private function url(string $file): string {
    return base_path() . $this->path . '/' . $file;
  }

  /**
   * Both settings of aggregation.
   *
   * @return array<string, array{bool}>
   *   Data sets.
   */
  public static function aggregation(): array {
    return ['aggregation off' => [FALSE], 'aggregation on' => [TRUE]];
  }

  /**
   * A content-hashed entry is printed with no query, and only once.
   */
  #[DataProvider('aggregation')]
  public function testHashedEntryHasNoQuery(bool $optimize): void {
    $scripts = $this->scripts('hashed', $optimize);

    $this->assertCount(1, $scripts);
    $this->assertSame($this->url('hashed/script.Ab12Cd34.min.js'), $scripts[0]['src']);
    $this->assertSame('module', $scripts[0]['type']);
    $this->assertTrue($scripts[0]['async']);
  }

  /**
   * An entry left at the default `preprocess: true` leaves the aggregate.
   *
   * An aggregate concatenates classic scripts under /sites/…/files/js/, where
   * a module's relative imports would no longer resolve. The entry keeps its
   * own URL whatever the library says.
   */
  #[DataProvider('aggregation')]
  public function testHashedEntryIsNeverAggregated(bool $optimize): void {
    $scripts = $this->scripts('hashed_preprocess', $optimize);

    $this->assertCount(1, $scripts);
    $this->assertSame($this->url('hashed/script.Ab12Cd34.min.js'), $scripts[0]['src']);
    $this->assertSame('module', $scripts[0]['type']);
  }

  /**
   * A file whose name carries no hash keeps Drupal's cache-busting query.
   */
  #[DataProvider('aggregation')]
  public function testUnhashedEntryKeepsQuery(bool $optimize): void {
    $scripts = $this->scripts('unhashed', $optimize);

    $this->assertCount(1, $scripts);
    $this->assertStringStartsWith($this->url('unhashed/app.js') . '?', $scripts[0]['src']);
  }

  /**
   * No manifest, or no opt-in: the declared file, with its query, as before.
   */
  #[DataProvider('aggregation')]
  public function testUntouchedLibrariesKeepQuery(bool $optimize): void {
    $this->assertStringStartsWith($this->url('no_manifest/script.js') . '?', $this->scripts('no_manifest', $optimize)[0]['src']);
    $this->assertStringStartsWith($this->url('plain/plain.js') . '?', $this->scripts('plain', $optimize)[0]['src']);
  }

  /**
   * Map form: each hashed entry loses its query, order and others hold.
   */
  #[DataProvider('aggregation')]
  public function testMappedEntriesKeepOrder(bool $optimize): void {
    $src = array_column($this->scripts('mapped', $optimize), 'src');

    $this->assertCount(3, $src);
    $this->assertStringStartsWith($this->url('mapped/first.js') . '?', $src[0]);
    $this->assertSame($this->url('mapped/a.Ef56Gh78.js'), $src[1]);
    $this->assertSame($this->url('mapped/b.Ij90Kl12.min.js'), $src[2]);
  }

  /**
   * A descriptive name is not a content hash: the query stays.
   */
  #[DataProvider('aggregation')]
  public function testDescriptiveNameKeepsQuery(bool $optimize): void {
    $src = $this->scripts('descriptive', $optimize)[0]['src'];

    $this->assertStringStartsWith($this->url('descriptive/script.standalone.js') . '?', $src);
  }

  /**
   * Aggregates around the entry are built with the deltas the page named.
   *
   * The aggregate controller resolves the libraries again, js_alter included,
   * and picks its group by delta. Were the entry counted differently there
   * than on the page, the group after it would serve the wrong scripts.
   */
  public function testAggregatesAroundTheEntryServeTheirOwnScripts(): void {
    $src = array_column($this->scripts('mixed', TRUE), 'src');

    $this->assertCount(3, $src);
    $this->assertSame($this->url('mixed/entry.Mn34Op56.min.js'), $src[1]);

    $controller = JsAssetController::create($this->container);
    foreach ([0 => 'dkOne', 2 => 'dkTwo'] as $index => $marker) {
      [$path, $queryString] = explode('?', $src[$index], 2);
      parse_str($queryString, $query);
      $this->assertSame((string) $index, $query['delta']);
      $response = $controller->deliver(new Request($query), basename($path));

      $this->assertSame(200, $response->getStatusCode());
      $content = (string) $response->getContent();
      $this->assertStringContainsString($marker, $content);
      $this->assertStringNotContainsString($marker === 'dkOne' ? 'dkTwo' : 'dkOne', $content);
    }
  }

  /**
   * A hashed entry with no attributes leaves the aggregate it was part of.
   *
   * Core would concatenate it with the classic scripts around it, where an ES
   * module's relative imports cannot resolve. The kit prints it on its own;
   * the aggregate splits in two, and each half still serves its own script.
   */
  public function testEntryWithoutAttributesSplitsTheAggregate(): void {
    $src = array_column($this->scripts('bare', TRUE), 'src');

    $this->assertCount(3, $src);
    $this->assertSame($this->url('bare/entry.Qr78St90.min.js'), $src[1]);

    $controller = JsAssetController::create($this->container);
    foreach ([0 => 'dkBareOne', 2 => 'dkBareTwo'] as $index => $marker) {
      [$path, $queryString] = explode('?', $src[$index], 2);
      parse_str($queryString, $query);
      $this->assertSame((string) $index, $query['delta']);
      $response = $controller->deliver(new Request($query), basename($path));

      $this->assertSame(200, $response->getStatusCode());
      $content = (string) $response->getContent();
      $this->assertStringContainsString($marker, $content);
      $this->assertStringNotContainsString('dkBareEntry', $content);
    }
  }

  /**
   * One cached URL serves every domain of a multi-domain site.
   *
   * The URL is made in hook_js_alter(), whose result AssetResolver caches
   * without the host. It is root-relative, so a request on another domain
   * gets the same, still correct, path.
   */
  #[DataProvider('aggregation')]
  public function testUrlIsTheSameOnEveryDomain(bool $optimize): void {
    $stack = $this->container->get('request_stack');
    $urls = [];
    foreach (['https://www.example.cz/', 'https://www.example.sk/'] as $host) {
      $stack->push(Request::create($host));
      $urls[] = $this->scripts('hashed', $optimize)[0]['src'];
      $stack->pop();
    }

    $this->assertSame($this->url('hashed/script.Ab12Cd34.min.js'), $urls[0]);
    $this->assertSame($urls[0], $urls[1]);
  }

}
