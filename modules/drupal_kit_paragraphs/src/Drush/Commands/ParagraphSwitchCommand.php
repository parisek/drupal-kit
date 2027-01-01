<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs\Drush\Commands;

use Drupal\drupal_kit_paragraphs\Command\ParagraphSwitchCommand as CoreCommand;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Lets Drush 13 find the `drupal-kit:paragraph-switch` command.
 *
 * Drush 13 looks only in this folder and builds the class with create(). PHP
 * does not inherit attributes, so the command is named again. Nothing loads
 * this file with Drush 15, which has no AutowireTrait. It goes together with
 * the support of Drush 13.
 */
#[AsCommand(
  name: CoreCommand::NAME,
  description: CoreCommand::DESCRIPTION,
  aliases: CoreCommand::ALIASES,
  usages: CoreCommand::USAGES,
)]
final class ParagraphSwitchCommand extends CoreCommand {

  use AutowireTrait;

}
