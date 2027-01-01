<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs\Command;

use Drupal\Core\DrupalKernelInterface;
use Drupal\drupal_kit\Command\OutputFormat;
use Drupal\drupal_kit_paragraphs\Mapper\ComponentFileSourceChecker;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Checks the component PHP files against the file rules. For CI.
 *
 * A component PHP file is `<name>/<name>.php` beside `<name>.twig` or
 * `<name>.yaml`. Each one must follow the rules of ComponentFileSourceChecker.
 * The command exits with an error when a file breaks them.
 *
 * Core finds the class for `dr` by its attribute and its folder. It must not
 * use a Drush class. Drush 13 loads the subclass in src/Drush/Commands.
 */
#[AsCommand(
  name: self::NAME,
  description: self::DESCRIPTION,
  aliases: self::ALIASES,
  usages: self::USAGES,
)]
class LintComponentsCommand {

  public const NAME = 'drupal-kit:lint-components';

  public const DESCRIPTION = 'Checks the component PHP files against the file rules. For CI.';

  public const ALIASES = ['dklc'];

  public const USAGES = ['drupal-kit:lint-components themes/custom'];

  /**
   * Folders that the command never enters.
   */
  private const SKIP_DIRECTORIES = ['node_modules', 'vendor', '.git'];

  public function __construct(
    #[Autowire(service: 'kernel')]
    protected readonly DrupalKernelInterface $kernel,
  ) {}

  /**
   * Checks the files and prints one row for each.
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   The input.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output.
   * @param string[] $paths
   *   The folders to scan.
   * @param \Drupal\drupal_kit\Command\OutputFormat $format
   *   The output format.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Argument('Folders to scan, relative to the Drupal root or absolute. The default is themes/custom.')]
    array $paths = [],
    #[Option('The output format: table, json or yaml.')]
    OutputFormat $format = OutputFormat::Yaml,
  ): int {
    $rows = [];
    $failed = [];
    foreach ($this->findComponentFiles($paths === [] ? ['themes/custom'] : $paths) as $file) {
      $source = file_get_contents($file);
      $reason = $source === FALSE ? 'it cannot be read' : ComponentFileSourceChecker::check($source);
      if ($reason !== NULL) {
        $failed[] = $file . ': FAIL: ' . $reason;
      }
      $rows[] = ['file' => $file, 'result' => $reason === NULL ? 'ok' : 'FAIL: ' . $reason];
    }
    if ($rows === []) {
      throw new \RuntimeException('No component PHP file found. Check the paths.');
    }
    if ($failed !== []) {
      (new SymfonyStyle($input, $output))->error(sprintf('%d of %d component PHP files break the rules.', count($failed), count($rows)));
      $output->writeln($failed, OutputInterface::OUTPUT_RAW);
      throw new \RuntimeException('Component PHP lint failed.');
    }
    $format->writeRows($output, $rows);

    return Command::SUCCESS;
  }

  /**
   * Finds `<name>/<name>.php` files that have a template or definition beside.
   *
   * @param string[] $paths
   *   The folders to scan.
   *
   * @return string[]
   *   The file paths, sorted.
   */
  private function findComponentFiles(array $paths): array {
    $found = [];
    $visited = [];
    foreach ($paths as $path) {
      $root = str_starts_with($path, '/') ? $path : $this->kernel->getAppRoot() . '/' . $path;
      if (!is_dir($root)) {
        throw new \InvalidArgumentException(sprintf('%s is not a folder.', $root));
      }
      $this->scan($root, $found, $visited, basename(rtrim($root, '/')));
    }
    sort($found);
    return array_values(array_unique($found));
  }

  /**
   * Scans one folder, follows symbolic links and stops on a cycle.
   *
   * @param string $directory
   *   The folder.
   * @param string[] $found
   *   The result, by reference.
   * @param array<string, true> $visited
   *   Label and real path pairs already scanned, by reference.
   * @param string $label
   *   The name the folder has where it was found. A symbolic link can carry
   *   another name than its target, and the component name follows the link,
   *   as the loader does.
   */
  private function scan(string $directory, array &$found, array &$visited, string $label): void {
    $real = realpath($directory);
    if ($real === FALSE || isset($visited[$label . '|' . $real])) {
      return;
    }
    $visited[$label . '|' . $real] = TRUE;

    foreach (scandir($real) ?: [] as $entry) {
      if ($entry === '.' || $entry === '..') {
        continue;
      }
      $path = $real . '/' . $entry;
      if (is_dir($path)) {
        if (!in_array($entry, self::SKIP_DIRECTORIES, TRUE)) {
          $this->scan($path, $found, $visited, $entry);
        }
        continue;
      }
      if (!is_file($path) || pathinfo($entry, PATHINFO_EXTENSION) !== 'php') {
        continue;
      }
      $name = basename($entry, '.php');
      if ($label === $name && (is_file("$real/$name.twig") || is_file("$real/$name.yaml"))) {
        $found[] = $path;
      }
    }
  }

}
