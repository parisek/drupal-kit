<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs\Command;

use Drupal\drupal_kit\Command\OutputFormat;
use Drupal\drupal_kit_paragraphs\Display\ParagraphDisplaySwitcher;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Moves a paragraph bundle between the legacy display and the component.
 *
 * Swaps the extra field on the view display. The legacy settings are kept in
 * State, so `legacy` restores them. No release and no config import is
 * needed. Render caches clear through the display's cache tags.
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
class ParagraphSwitchCommand {

  public const NAME = 'drupal-kit:paragraph-switch';

  public const DESCRIPTION = 'Moves a paragraph bundle between the legacy display and the component.';

  public const ALIASES = ['dkps'];

  public const USAGES = [
    'drupal-kit:paragraph-switch contact component',
    'drupal-kit:paragraph-switch contact legacy',
  ];

  public function __construct(
    #[Autowire(service: 'drupal_kit.paragraph_display_switcher')]
    protected readonly ParagraphDisplaySwitcher $switcher,
  ) {}

  /**
   * Switches the bundle and prints what happened.
   */
  public function __invoke(
    OutputInterface $output,
    #[Argument('The paragraph bundle.')]
    string $bundle,
    #[Argument('"component" or "legacy".')]
    string $target,
    #[Option('The view mode of the display.')]
    string $viewMode = 'default',
    #[Option('The legacy extra field on the display.')]
    string $legacyField = ParagraphDisplaySwitcher::DEFAULT_LEGACY_FIELD,
    #[Option('Print the plan and save nothing.')]
    bool $dryRun = FALSE,
    #[Option('The output format: table, json or yaml.')]
    OutputFormat $format = OutputFormat::Yaml,
  ): int {
    $format->writeProperties($output, $this->switcher->switch($bundle, $target, $viewMode, $legacyField, $dryRun));

    return Command::SUCCESS;
  }

}
