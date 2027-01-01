<?php

declare(strict_types=1);

namespace Drupal\drupal_kit\Command;

use Drupal\drupal_kit\Services\ConfigApplier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Creates (and optionally updates) an explicit list of config objects.
 *
 * Never touches config outside the given list, and never deletes
 * anything. This is the supported alternative to a full config import
 * on this stack, which would overwrite production UI edits. See the
 * ConfigApplier README section for the hook_post_update_NAME() pattern
 * this command is a manual front end for.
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
class ConfigApplyCommand {

  public const NAME = 'kit:config-apply';

  public const DESCRIPTION = 'Creates (and optionally updates) an explicit list of config objects.';

  public const ALIASES = ['kca'];

  public const USAGES = [
    'kit:config-apply --names=paragraphs.paragraphs_type.hero,field.storage.paragraph.field_hero_image,field.field.paragraph.hero.field_hero_image',
    'kit:config-apply --names-file=../config-deploy/hero.txt --dry-run',
  ];

  public function __construct(
    // The service id is named because the kit does not register ConfigApplier
    // under its class name.
    #[Autowire(service: 'drupal_kit.config_applier')]
    protected readonly ConfigApplier $configApplier,
  ) {}

  /**
   * Applies the named config objects and prints the plan.
   *
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output.
   * @param string $configDir
   *   The directory to read from.
   * @param string $names
   *   The config names.
   * @param string $namesFile
   *   A file with more config names.
   * @param string $update
   *   The names that may change.
   * @param string[] $expectHash
   *   The name=hash pairs.
   * @param bool $dryRun
   *   When TRUE, nothing changes.
   * @param \Drupal\drupal_kit\Command\OutputFormat $format
   *   The output format.
   */
  public function __invoke(
    OutputInterface $output,
    #[Option('Directory to read config from.')]
    string $configDir = 'config/sync',
    #[Option('Comma-separated config object names.')]
    string $names = '',
    #[Option('Path to a file with one config name per line (# comments allowed). Combined with --names when both are given.')]
    string $namesFile = '',
    #[Option('Comma-separated config names allowed to change if they already exist. Never deletes.')]
    string $update = '',
    #[Option('Repeatable name=hash pairs; refuses an --update entry whose active value does not hash to this. Give multiple times or comma-separate.')]
    array $expectHash = [],
    #[Option('Print the plan and change nothing.')]
    bool $dryRun = FALSE,
    #[Option('The output format: table, json or yaml.')]
    OutputFormat $format = OutputFormat::Yaml,
  ): int {
    $list = $this->splitList($names);
    if ($namesFile !== '') {
      $list = array_merge($list, $this->readNamesFile($namesFile));
    }
    if ($list === []) {
      throw new \InvalidArgumentException('Give at least one config name via --names or --names-file. This command never applies "everything".');
    }

    $format->writeRows($output, $this->configApplier->apply(
      $configDir,
      $list,
      $this->splitList($update),
      $this->parseHashes($expectHash),
      $dryRun,
    ));

    return Command::SUCCESS;
  }

  /**
   * Splits a comma-separated option value into trimmed, non-empty items.
   *
   * @return string[]
   *   The trimmed, non-empty items.
   */
  private function splitList(string $value): array {
    return array_values(array_filter(array_map('trim', explode(',', $value))));
  }

  /**
   * Reads config names from a list file, one per line, `#` comments allowed.
   *
   * @return string[]
   *   The config names found in the file.
   */
  private function readNamesFile(string $path): array {
    if (!is_readable($path)) {
      throw new \InvalidArgumentException("Cannot read names file: $path");
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $names = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line === '' || str_starts_with($line, '#')) {
        continue;
      }
      $names[] = $line;
    }
    return $names;
  }

  /**
   * Parses repeatable/comma-separated name=hash pairs into a name-keyed map.
   *
   * @param string[] $pairs
   *   The raw --expect-hash option values.
   *
   * @return array<string, string>
   *   Config name => expected hash.
   */
  private function parseHashes(array $pairs): array {
    $hashes = [];
    foreach ($pairs as $pair) {
      foreach ($this->splitList($pair) as $item) {
        [$name, $hash] = array_pad(explode('=', $item, 2), 2, '');
        if ($name === '' || $hash === '') {
          throw new \InvalidArgumentException("Malformed --expect-hash entry: $item (want name=hash)");
        }
        $hashes[$name] = $hash;
      }
    }
    return $hashes;
  }

}
