<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Unit\Command;

use Drupal\drupal_kit\Command\ConfigApplyCommand;
use Drupal\drupal_kit\Drush\Commands\ConfigApplyCommand as DrushConfigApplyCommand;
use Drupal\drupal_kit\Services\ConfigApplier;
use Drupal\drupal_kit_paragraphs\Command\LintComponentsCommand;
use Drupal\drupal_kit_paragraphs\Command\ParagraphMapCommand;
use Drupal\drupal_kit_paragraphs\Command\ParagraphSwitchCommand;
use Drupal\drupal_kit_paragraphs\Drush\Commands\LintComponentsCommand as DrushLintComponentsCommand;
use Drupal\drupal_kit_paragraphs\Drush\Commands\ParagraphMapCommand as DrushParagraphMapCommand;
use Drupal\drupal_kit_paragraphs\Drush\Commands\ParagraphSwitchCommand as DrushParagraphSwitchCommand;
use Drush\Commands\AutowireTrait;
use Drush\Runtime\ServiceManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Pins what Drush 13 needs to list and build the commands.
 *
 * Drush 13 finds a module's commands only in `src/Drush/Commands`, and builds
 * one through its static `create()` method. A class that fails either rule
 * works when a test builds it by hand, and the command is still missing from
 * `drush list`. Drush 15 has none of this: it leaves the commands to
 * `dr`, which CommandDiscoveryKernelTest covers.
 *
 * @group drupal_kit
 */
final class DrushCommandDiscoveryTest extends TestCase {

  /**
   * The command classes and the thin Drush class of each.
   *
   * @return array<string, array{class-string, class-string, string}>
   *   The command, its Drush class and the folder of the module.
   */
  public static function commands(): array {
    return [
      'kit:config-apply' => [
        ConfigApplyCommand::class,
        DrushConfigApplyCommand::class,
        '',
      ],
      'drupal-kit:paragraph-map' => [
        ParagraphMapCommand::class,
        DrushParagraphMapCommand::class,
        '/modules/drupal_kit_paragraphs',
      ],
      'drupal-kit:paragraph-switch' => [
        ParagraphSwitchCommand::class,
        DrushParagraphSwitchCommand::class,
        '/modules/drupal_kit_paragraphs',
      ],
      'drupal-kit:lint-components' => [
        LintComponentsCommand::class,
        DrushLintComponentsCommand::class,
        '/modules/drupal_kit_paragraphs',
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!trait_exists(AutowireTrait::class)) {
      $this->markTestSkipped('Drush 13 is not installed.');
    }
  }

  /**
   * Drush's own module discovery finds the thin class.
   *
   * @param class-string $command
   *   The command.
   * @param class-string $drush
   *   Its Drush class.
   * @param string $module
   *   The folder of the module.
   */
  #[DataProvider('commands')]
  public function testDrushDiscoversTheCommand(string $command, string $drush, string $module): void {
    // The same call Drush makes in DrupalBoot8::addDrupalModuleDrushCommands().
    $manager = (new \ReflectionClass(ServiceManager::class))->newInstanceWithoutConstructor();
    $namespace = substr($drush, 0, (int) strpos($drush, '\\Commands\\'));
    $classes = $manager->discoverModuleCommands([dirname(__DIR__, 4) . $module . '/src/Drush/'], '\\' . $namespace);

    $this->assertContains($drush, array_map(fn (string $class): string => ltrim($class, '\\'), $classes));
  }

  /**
   * The thin class carries the same name, aliases and help as the command.
   *
   * PHP does not inherit attributes, so each class states its own.
   *
   * @param class-string $command
   *   The command.
   * @param class-string $drush
   *   Its Drush class.
   */
  #[DataProvider('commands')]
  public function testBothClassesDescribeTheSameCommand(string $command, string $drush): void {
    $this->assertTrue(is_subclass_of($drush, $command));
    $this->assertEquals($this->attribute($command), $this->attribute($drush));
    $this->assertStringStartsWith((string) $this->dataName() . '|', $this->attribute($drush)->name);
  }

  /**
   * Drush builds the command from the container, with the kit's service.
   */
  public function testDrushBuildsTheCommandFromTheContainer(): void {
    $container = new ContainerBuilder();
    $container->set('drupal_kit.config_applier', $this->createMock(ConfigApplier::class));

    $this->assertInstanceOf(DrushConfigApplyCommand::class, DrushConfigApplyCommand::create($container));
  }

  /**
   * Returns the command attribute of a class.
   *
   * @param class-string $class
   *   The class.
   */
  private function attribute(string $class): AsCommand {
    $attributes = (new \ReflectionClass($class))->getAttributes(AsCommand::class);
    $this->assertCount(1, $attributes, $class);

    return $attributes[0]->newInstance();
  }

}
