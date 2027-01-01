<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Unit\Command;

use Drupal\drupal_kit\Command\ConfigApplyCommand;
use Drupal\drupal_kit\Services\ConfigApplier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Unit tests for the option parsing and wiring of `kit:config-apply`.
 *
 * ConfigApplier itself is mocked; the behavior under test is entirely in
 * the command — splitting --names, reading --names-file, parsing
 * --expect-hash pairs, and refusing to run with no names at all.
 *
 * @coversDefaultClass \Drupal\drupal_kit\Command\ConfigApplyCommand
 * @group drupal_kit
 */
final class ConfigApplyCommandTest extends TestCase {

  /**
   * Runs the command with an applier that expects the given arguments.
   *
   * @param array<string, mixed> $input
   *   The command line options.
   * @param array<int, mixed> $expected
   *   The arguments ConfigApplier::apply() must get.
   * @param array<int, array<string, string>> $plan
   *   The plan it returns.
   */
  private function runExpecting(array $input, array $expected, array $plan = []): CommandTester {
    $applier = $this->createMock(ConfigApplier::class);
    $applier->expects($this->once())->method('apply')->with(...$expected)->willReturn($plan);
    $tester = new CommandTester(new ConfigApplyCommand($applier));
    $this->assertSame(Command::SUCCESS, $tester->execute($input));

    return $tester;
  }

  /**
   * Runs the command with an applier that must not be called.
   *
   * @param array<string, mixed> $input
   *   The command line options.
   */
  private function runRefused(array $input): void {
    $applier = $this->createMock(ConfigApplier::class);
    $applier->expects($this->never())->method('apply');
    (new CommandTester(new ConfigApplyCommand($applier)))->execute($input);
  }

  /**
   * Names from comma separated option, and the plan as YAML by default.
   */
  public function testNamesFromCommaSeparatedOption(): void {
    $tester = $this->runExpecting(
      ['--names' => 'a.b, c.d'],
      ['config/sync', ['a.b', 'c.d'], [], [], FALSE],
      [['name' => 'a.b', 'action' => 'CREATE', 'reason' => '']],
    );

    $this->assertSame("-\n  name: a.b\n  action: CREATE\n  reason: ''\n\n", $tester->getDisplay(TRUE));
  }

  /**
   * The format option changes the output.
   */
  public function testFormatOption(): void {
    $plan = [['name' => 'a.b', 'action' => 'CREATE', 'reason' => '']];
    $tester = $this->runExpecting(
      ['--names' => 'a.b', '--format' => 'json'],
      ['config/sync', ['a.b'], [], [], FALSE],
      $plan,
    );

    $this->assertSame($plan, json_decode($tester->getDisplay(), TRUE));
  }

  /**
   * An unknown format is refused before anything is written.
   */
  public function testUnknownFormatIsRefused(): void {
    $this->expectException(InvalidOptionException::class);
    $this->runRefused(['--names' => 'a.b', '--format' => 'csv']);
  }

  /**
   * Names file is merged with names option.
   */
  public function testNamesFileIsMergedWithNamesOption(): void {
    $file = tempnam(sys_get_temp_dir(), 'kit_names_');
    $this->assertIsString($file);
    file_put_contents($file, "# comment\na.b\n\nc.d\n");

    try {
      $this->runExpecting(
        ['--names' => 'e.f', '--names-file' => $file],
        ['config/sync', ['e.f', 'a.b', 'c.d'], [], [], FALSE],
      );
    }
    finally {
      unlink($file);
    }
  }

  /**
   * Throws without any names.
   */
  public function testThrowsWithoutAnyNames(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('This command never applies "everything"');
    $this->runRefused([]);
  }

  /**
   * Update, expect hash, config dir and dry run are passed through.
   */
  public function testOptionsArePassedThrough(): void {
    $this->runExpecting(
      [
        '--config-dir' => '../deploy',
        '--names' => 'a.b',
        '--update' => 'a.b',
        '--expect-hash' => ['a.b=deadbeef'],
        '--dry-run' => TRUE,
      ],
      ['../deploy', ['a.b'], ['a.b'], ['a.b' => 'deadbeef'], TRUE],
    );
  }

  /**
   * Expect hash accepts comma separated pairs and repeated options.
   */
  public function testExpectHashAcceptsCommaSeparatedPairsToo(): void {
    $this->runExpecting(
      ['--names' => 'a.b', '--expect-hash' => ['a.b=aaa,c.d=bbb', 'e.f=ccc']],
      ['config/sync', ['a.b'], [], ['a.b' => 'aaa', 'c.d' => 'bbb', 'e.f' => 'ccc'], FALSE],
    );
  }

  /**
   * Malformed expect hash throws.
   */
  public function testMalformedExpectHashThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Malformed --expect-hash entry: a.b');
    $this->runRefused(['--names' => 'a.b', '--expect-hash' => ['a.b']]);
  }

  /**
   * Unreadable names file throws.
   */
  public function testUnreadableNamesFileThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Cannot read names file');
    $this->runRefused(['--names-file' => '/nonexistent/path/kit-names.txt']);
  }

}
