<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\Command;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;

/**
 * Pins that core's `dr` lists and builds the commands of the kit.
 *
 * Core finds them in `src/Command` and autowires them when it builds the
 * container. A wrong service id fails here, and not first on a site.
 *
 * @group drupal_kit
 */
final class CommandDiscoveryKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'entity_reference_revisions',
    'paragraphs',
    'extra_field',
    'drupal_kit',
    'drupal_kit_paragraphs',
  ];

  /**
   * The names and aliases.
   *
   * @return array<string, array{string, string}>
   *   The name and the alias of each command.
   */
  public static function commands(): array {
    return [
      'config apply' => ['kit:config-apply', 'kca'],
      'paragraph map' => ['drupal-kit:paragraph-map', 'dkpm'],
      'paragraph switch' => ['drupal-kit:paragraph-switch', 'dkps'],
      'lint components' => ['drupal-kit:lint-components', 'dklc'],
    ];
  }

  /**
   * The command loader of core has each command under its name and alias.
   */
  #[DataProvider('commands')]
  public function testCoreBuildsTheCommand(string $name, string $alias): void {
    $loader = $this->container->get('console.command_loader');

    $this->assertTrue($loader->has($alias));
    $command = $loader->get($name);
    $this->assertInstanceOf(Command::class, $command);
    $this->assertSame([$alias], $command->getAliases());
    $this->assertTrue($command->getDefinition()->hasOption('format'));
  }

  /**
   * No command names a Drush class, because Drush 15 has none of them.
   */
  public function testCommandsDoNotDependOnDrush(): void {
    $root = dirname(__DIR__, 4);
    $files = array_merge(
      glob($root . '/src/Command/*.php') ?: [],
      glob($root . '/modules/*/src/Command/*.php') ?: [],
    );

    $this->assertGreaterThanOrEqual(5, count($files));
    foreach ($files as $file) {
      $this->assertDoesNotMatchRegularExpression('/^use (Drush|Consolidation|Robo)\\\\/m', (string) file_get_contents($file), $file);
    }
  }

}
