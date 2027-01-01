<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Unit\Command;

use Drupal\drupal_kit_paragraphs\Command\ParagraphSwitchCommand;
use Drupal\drupal_kit_paragraphs\Display\ParagraphDisplaySwitcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Unit tests for `drupal-kit:paragraph-switch`.
 *
 * @coversDefaultClass \Drupal\drupal_kit_paragraphs\Command\ParagraphSwitchCommand
 * @group drupal_kit
 */
final class ParagraphSwitchCommandTest extends TestCase {

  private const RESULT = [
    'display' => 'paragraph.hero.default',
    'target' => 'component',
    'changed' => TRUE,
    'saved' => FALSE,
    'note' => 'Dry run. Nothing was saved.',
  ];

  /**
   * The defaults save the default view mode.
   */
  public function testDefaults(): void {
    $switcher = $this->createMock(ParagraphDisplaySwitcher::class);
    $switcher->expects($this->once())->method('switch')
      ->with('hero', 'component', 'default', ParagraphDisplaySwitcher::DEFAULT_LEGACY_FIELD, FALSE)
      ->willReturn(self::RESULT);
    $tester = new CommandTester(new ParagraphSwitchCommand($switcher));

    $this->assertSame(Command::SUCCESS, $tester->execute(['bundle' => 'hero', 'target' => 'component']));
    $this->assertSame("display: paragraph.hero.default\ntarget: component\nchanged: true\nsaved: false\nnote: 'Dry run. Nothing was saved.'\n\n", $tester->getDisplay(TRUE));
  }

  /**
   * Every option reaches the switcher.
   */
  public function testOptions(): void {
    $switcher = $this->createMock(ParagraphDisplaySwitcher::class);
    $switcher->expects($this->once())->method('switch')
      ->with('hero', 'legacy', 'full', 'extra_field_old', TRUE)
      ->willReturn(self::RESULT);
    $tester = new CommandTester(new ParagraphSwitchCommand($switcher));

    $tester->execute([
      'bundle' => 'hero',
      'target' => 'legacy',
      '--view-mode' => 'full',
      '--legacy-field' => 'extra_field_old',
      '--dry-run' => TRUE,
      '--format' => 'json',
    ]);
    $this->assertSame(self::RESULT, json_decode($tester->getDisplay(), TRUE));
  }

}
