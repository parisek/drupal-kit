<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Unit\Command;

use Drupal\Core\DrupalKernelInterface;
use Drupal\drupal_kit_paragraphs\Command\LintComponentsCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Unit tests for `drupal-kit:lint-components`, on a real folder.
 *
 * @coversDefaultClass \Drupal\drupal_kit_paragraphs\Command\LintComponentsCommand
 * @group drupal_kit
 */
final class LintComponentsCommandTest extends TestCase {

  private const GOOD = "<?php\n\ndeclare(strict_types=1);\n\nreturn static function (\$mapping): void {\n};\n";

  /**
   * The Drupal root of the test.
   */
  private string $root;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $root = sys_get_temp_dir() . '/kit_lint_' . bin2hex(random_bytes(6));
    mkdir($root . '/themes/custom', 0777, TRUE);
    $this->root = (string) realpath($root);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    (new Filesystem())->remove($this->root);
    parent::tearDown();
  }

  /**
   * Writes one component with a template.
   */
  private function component(string $folder, string $source): string {
    $name = basename($folder);
    (new Filesystem())->dumpFile("$this->root/$folder/$name.twig", '');
    (new Filesystem())->dumpFile("$this->root/$folder/$name.php", $source);

    return "$this->root/$folder/$name.php";
  }

  /**
   * Builds a tester for the command.
   */
  private function tester(): CommandTester {
    $kernel = $this->createMock(DrupalKernelInterface::class);
    $kernel->method('getAppRoot')->willReturn($this->root);

    return new CommandTester(new LintComponentsCommand($kernel));
  }

  /**
   * Without a path the command scans the custom themes, sorted.
   *
   * Skipped folders and a PHP file without a template do not count. A
   * symbolic link that leads back to its parent does not loop.
   */
  public function testScansTheCustomThemesByDefault(): void {
    $signpost = $this->component('themes/custom/x/signpost', self::GOOD);
    $hero = $this->component('themes/custom/x/hero', self::GOOD);
    $this->component('themes/custom/x/node_modules/evil', '<?php echo 1;');
    (new Filesystem())->dumpFile("$this->root/themes/custom/x/lonely/lonely.php", '<?php echo 1;');
    symlink("$this->root/themes/custom/x", "$this->root/themes/custom/x/loop");

    $tester = $this->tester();
    $this->assertSame(Command::SUCCESS, $tester->execute(['--format' => 'json']));
    $this->assertSame([
      ['file' => $hero, 'result' => 'ok'],
      ['file' => $signpost, 'result' => 'ok'],
    ], json_decode($tester->getDisplay(), TRUE));
  }

  /**
   * Several paths, relative to the root and absolute.
   */
  public function testScansTheGivenPaths(): void {
    $a = $this->component('a/one', self::GOOD);
    $b = $this->component('b/two', self::GOOD);
    $this->component('c/three', '<?php echo 1;');

    $tester = $this->tester();
    $tester->execute(['paths' => ['a', "$this->root/b"], '--format' => 'json']);
    $this->assertSame([$a, $b], array_column(json_decode($tester->getDisplay(), TRUE), 'file'));
  }

  /**
   * A file that breaks the rules is named, and the command fails.
   *
   * CI depends on the error: the exception gives a non-zero exit code.
   */
  public function testBrokenFileFails(): void {
    $this->component('themes/custom/x/hero', self::GOOD);
    $bad = $this->component('themes/custom/x/bad', '<?php echo "x";');

    $tester = $this->tester();
    try {
      $tester->execute([]);
      $this->fail('The command passed.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('Component PHP lint failed.', $e->getMessage());
    }
    $this->assertStringContainsString('1 of 2 component PHP files break the rules.', $tester->getDisplay());
    $this->assertStringContainsString($bad . ': FAIL: ', $tester->getDisplay());
    $this->assertStringNotContainsString('hero.php', $tester->getDisplay());
  }

  /**
   * Nothing to check is an error, so a wrong path cannot pass CI.
   */
  public function testNoFileFails(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('No component PHP file found. Check the paths.');
    $this->tester()->execute([]);
  }

  /**
   * A folder that does not exist is an error.
   */
  public function testMissingFolderFails(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('nowhere is not a folder.');
    $this->tester()->execute(['paths' => ['nowhere']]);
  }

}
