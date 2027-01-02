<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\Services;

use Drupal\Tests\drupal_kit\Kernel\ResizerKernelTestBase;
use Drupal\drupal_kit\Services\Resizer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the `srcset` list: several files per variant, off by default.
 *
 * The tests write real files and compare the listed widths with the files on
 * the disk, because a wrong `w` descriptor is invisible in the markup.
 */
#[Group('drupal_kit')]
#[RunTestsInSeparateProcesses]
class ResizerSrcsetKernelTest extends ResizerKernelTestBase {

  /**
   * Without the setting, an entry has the keys it always had.
   */
  public function testNoListWithoutTheSetting(): void {
    $image = $this->createImage(1000, 800);

    $missing = Resizer::resizer($image, [['400', '200', '', 'crop']]);
    $this->setFactors([]);
    $empty = Resizer::resizer($image, [['400', '200', '', 'crop']]);

    $this->assertSame(['src', 'type', 'width', 'height', 'media'], array_keys($missing[0]));
    $this->assertSame($missing, $empty);
  }

  /**
   * The list holds the same cut at each factor, ascending, own file included.
   *
   * One test for all cases, because each test boots a container.
   */
  public function testWidths(): void {
    foreach (self::cases() as $case => [$source, $factors, $tuple, $own, $widths]) {
      $this->setFactors($factors);

      $result = Resizer::resizer($this->createImage($source[0], $source[1]), [$tuple]);

      $this->assertCount(2, $result, $case);
      $this->assertSame($own, [$result[0]['width'], $result[0]['height']], $case);
      $this->assertArrayNotHasKey('srcset', $result[1], "$case: the fallback stays one file.");
      $list = $result[0]['srcset'] ?? [];
      $this->assertSame($widths, array_column($list, 'width'), $case);
      foreach ($list as $file) {
        $this->assertSame(['src', 'width'], array_keys($file), $case);
        $this->assertSame($file['width'], $this->derivativeWidth($file['src']), "$case: the listed width is the width of the file.");
      }
      if ($list !== []) {
        $this->assertContains($result[0]['src'], array_column($list, 'src'), $case);
      }
    }
  }

  /**
   * Source size, factors, tuple, size of the own file, widths in the list.
   *
   * @return array<string, array{array{int<1, max>, int<1, max>}, list<float|int>, list<string>, array{int, int}, list<int>}>
   *   The cases by name.
   */
  private static function cases(): array {
    $wide = [1000, 800];
    $crop = ['400', '200', '', 'crop'];
    $big_crop = ['600', '300', '', 'crop'];
    $square = ['300', '300', '', 'crop'];
    $canvas = ['400', '400', '', 'canvas'];
    $smart = ['400', '200', '', 'smart_crop'];

    return [
      'crop' => [$wide, [0.5, 2], $crop, [400, 200], [200, 400, 800]],
      'crop stops at the width' => [$wide, [0.5, 2, 3], $big_crop, [600, 300], [300, 600, 1000]],
      'crop stops at the height' => [[1000, 400], [2], $square, [300, 300], [300, 400]],
      'crop of a small source' => [[300, 200], [0.5, 2], $crop, [400, 200], [200, 300, 400]],
      'scale by width' => [$wide, [0.5, 2], ['400', '', ''], [400, 320], [200, 400, 800]],
      'scale by height' => [$wide, [0.5, 2], ['', '400', ''], [500, 400], [250, 500, 1000]],
      'scale into a box' => [[1000, 250], [2], ['400', '400', ''], [400, 100], [400, 800]],
      'scale of a small source' => [[300, 200], [2], ['600', '', ''], [300, 200], []],
      'canvas' => [[1000, 250], [2], $canvas, [400, 400], [400, 800]],
      'smart crop has no list' => [$wide, [0.5, 2], $smart, [400, 200], []],
      'factor 1 and a repeated factor' => [$wide, [2, 1, 2], $crop, [400, 200], [400, 800]],
      'unusable factors' => [$wide, [0, -1, 2], $crop, [400, 200], [400, 800]],
    ];
  }

  /**
   * Each entry keeps its own list and its breakpoint.
   */
  public function testEachVariantHasItsOwnList(): void {
    $this->setFactors([2]);

    $result = Resizer::resizer($this->createImage(1000, 800), [
      ['100', '100', '', 'crop'],
      ['300', '200', '768', 'crop'],
    ]);

    $this->assertSame('(min-width: 768px)', $result[0]['media'] ?? NULL);
    $this->assertSame([300, 600], array_column($result[0]['srcset'] ?? [], 'width'));
    $this->assertSame([100, 200], array_column($result[1]['srcset'] ?? [], 'width'));
  }

  /**
   * A size whose width is already in the list writes no file.
   */
  public function testRepeatedWidthWritesNoFile(): void {
    $this->setFactors([0.5, 2]);

    Resizer::resizer($this->createImage(300, 200), [['600', '', '']]);

    $this->assertSame(['600-0-default'], array_values(array_diff((array) scandir('public://styles'), ['.', '..'])));
  }

  /**
   * An unknown source size gives no list: a file could be an enlargement.
   */
  public function testNoListForUnknownSourceSize(): void {
    $this->setFactors([0.5]);
    $image = ['width' => '', 'height' => ''] + $this->createImage(1000, 800);

    $this->assertArrayNotHasKey('srcset', Resizer::resizer($image, [['400', '200', '', 'crop']])[0]);
  }

  /**
   * A source that is not on this host gives no list.
   *
   * Stage File Proxy serves the file of the tuple from the origin. Nothing
   * says that the origin has the additional files, and a browser that picks a
   * missing file shows a broken image.
   */
  public function testNoListForSourceOnTheProxyOrigin(): void {
    $this->setFactors([0.5]);
    $GLOBALS['config']['stage_file_proxy.settings']['origin'] = 'https://example.com';
    $this->container->get('config.factory')->reset();
    $image = [
      'src' => '/sites/default/files/absent.png',
      'type' => 'image/png',
      'width' => 1000,
      'height' => 800,
    ];

    $result = Resizer::resizer($image, [['400', '200', '', 'crop']]);

    $this->assertCount(2, $result);
    $this->assertArrayNotHasKey('srcset', $result[0]);
  }

  /**
   * Writes the factors.
   *
   * @param list<float|int> $factors
   *   The value of drupal_kit.resizer:srcset.
   */
  protected function setFactors(array $factors): void {
    $this->config('drupal_kit.resizer')->set('srcset', $factors)->save();
  }

  /**
   * Writes a real PNG and returns its image array.
   *
   * @param int<1, max> $width
   *   The width.
   * @param int<1, max> $height
   *   The height.
   *
   * @return array{src: string, type: string, width: int, height: int}
   *   The image, as EntityHelper gives it.
   */
  protected function createImage(int $width, int $height): array {
    $name = "source-$width-$height.png";
    $gd = imagecreatetruecolor($width, $height);
    imagepng($gd, 'public://' . $name);

    return [
      'src' => '/sites/default/files/' . $name,
      'type' => 'image/png',
      'width' => $width,
      'height' => $height,
    ];
  }

  /**
   * The real width of the derivative behind a URL.
   */
  protected function derivativeWidth(string $url): int {
    $path = urldecode((string) parse_url($url, PHP_URL_PATH));
    $uri = 'public://' . substr($path, (int) strpos($path, 'styles/'));
    $this->assertFileExists($uri);
    $size = getimagesize($uri);
    $this->assertIsArray($size);

    return $size[0];
  }

}
