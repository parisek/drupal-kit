<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\Services;

use Drupal\Core\Site\Settings;
use Drupal\Tests\drupal_kit\Kernel\ResizerKernelTestBase;
use Drupal\drupal_kit\Services\Resizer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests which hosts count as the files of this site.
 */
#[Group('drupal_kit')]
#[RunTestsInSeparateProcesses]
class ResizerHostKernelTest extends ResizerKernelTestBase {

  /**
   * Only the host of the public files gives variants.
   *
   * The local file exists in each case, so the path alone always matches.
   */
  public function testOnlyTheOwnHostGivesVariants(): void {
    $this->createTestPngFile('photo.png');
    $path = '/sites/default/files/photo.png';
    $host = parse_url(\Drupal::service('file_url_generator')->generateAbsoluteString('public://photo.png'), PHP_URL_HOST);
    $this->assertIsString($host);

    $this->assertVariants(TRUE, $path);
    $this->assertVariants(TRUE, "http://$host$path");
    $this->assertVariants(TRUE, 'https://' . strtoupper($host) . ":8443$path");
    $this->assertVariants(FALSE, "https://other.example$path");
    $this->assertVariants(FALSE, "//other.example$path");
    $this->assertVariants(FALSE, 'https://other.example');
  }

  /**
   * The files can have a host of their own.
   */
  public function testHostOfThePublicFiles(): void {
    $this->createTestPngFile('photo.png');
    new Settings(['file_public_base_url' => 'https://static.example/sites/default/files'] + Settings::getAll());

    $this->assertVariants(TRUE, 'https://static.example/sites/default/files/photo.png');
    $this->assertVariants(FALSE, 'https://other.example/sites/default/files/photo.png');
  }

  /**
   * Asserts that a source gives a variant, or only the original.
   */
  private function assertVariants(bool $expected, string $src): void {
    $image = ['src' => $src, 'type' => 'image/png', 'width' => 1, 'height' => 1];
    $result = Resizer::resizer($image, [['1', '1', '', 'crop']]);

    $this->assertCount($expected ? 2 : 1, $result, $src);
    $this->assertSame($src, $result[count($result) - 1]['src']);
  }

}
