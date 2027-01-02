<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\Services;

use Drupal\Tests\drupal_kit\Kernel\ResizerKernelTestBase;
use Drupal\drupal_kit\Services\Resizer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests when an existing derivative is written again.
 */
#[Group('drupal_kit')]
#[RunTestsInSeparateProcesses]
class ResizerStaleDerivativeKernelTest extends ResizerKernelTestBase {

  private const SOURCE = 'public://photo.png';

  /**
   * A newer source replaces the derivative, any other source keeps it.
   */
  public function testDerivativeFollowsItsSource(): void {
    $now = time();
    $this->writeSource(300, 200);
    $derivative = $this->renderVariant(300, 200);
    $this->assertSame(300, $this->width($derivative));

    // Same name, new picture.
    touch($derivative, $now - 100);
    $this->writeSource(1000, 800);
    touch(self::SOURCE, $now - 50);
    $this->assertSame($derivative, $this->renderVariant(1000, 800));
    $this->assertSame(800, $this->width($derivative), 'A newer source is rendered again.');

    // A file that is up to date, and a source from the future, which would
    // otherwise be rendered again on every request.
    foreach (['older source' => $now - 200, 'future source' => $now + 3600] as $case => $source_time) {
      touch(self::SOURCE, $source_time);
      touch($derivative, $now - 100);
      $this->renderVariant(1000, 800);
      clearstatcache();
      $this->assertSame($now - 100, filemtime($derivative), "$case: the derivative is not written again.");
    }
  }

  /**
   * Writes the source image.
   *
   * @param int<1, max> $width
   *   The width.
   * @param int<1, max> $height
   *   The height.
   */
  private function writeSource(int $width, int $height): void {
    imagepng(imagecreatetruecolor($width, $height), self::SOURCE);
  }

  /**
   * Renders an 800 px variant and returns the URI of its file.
   */
  private function renderVariant(int $width, int $height): string {
    $result = Resizer::resizer([
      'src' => '/sites/default/files/photo.png',
      'type' => 'image/png',
      'width' => $width,
      'height' => $height,
    ], [['800', '', '']]);
    $this->assertCount(2, $result);
    $path = (string) parse_url($result[0]['src'], PHP_URL_PATH);

    return 'public://' . substr($path, (int) strpos($path, 'styles/'));
  }

  /**
   * The real width of a file.
   */
  private function width(string $uri): int {
    clearstatcache();
    $size = getimagesize($uri);
    $this->assertIsArray($size);

    return $size[0];
  }

}
