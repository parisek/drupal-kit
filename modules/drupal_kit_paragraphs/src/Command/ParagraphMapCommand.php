<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\drupal_kit\Command\OutputFormat;
use Drupal\drupal_kit_paragraphs\Mapper\ParagraphComponentMapperInterface;
use Drupal\paragraphs\ParagraphInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Explains how one paragraph is mapped to its component.
 *
 * Prints the component, the files that took part, the content keys, the step
 * that wrote each key (framework, definition, file alter, module hook, theme
 * hook) and the cache metadata. It changes nothing.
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
class ParagraphMapCommand {

  public const NAME = 'drupal-kit:paragraph-map';

  public const DESCRIPTION = 'Explains how one paragraph is mapped to its component.';

  public const ALIASES = ['dkpm'];

  public const USAGES = ['drupal-kit:paragraph-map 123 --format=json'];

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'drupal_kit.paragraph_component_mapper')]
    protected readonly ParagraphComponentMapperInterface $mapper,
  ) {}

  /**
   * Maps the paragraph and prints the report.
   */
  public function __invoke(
    OutputInterface $output,
    #[Argument('The paragraph id.')]
    int $id,
    #[Option('The view mode to map for.')]
    string $viewMode = 'default',
    #[Option('Map the translation in this language.')]
    string $langcode = '',
    #[Option('The output format: table, json or yaml.')]
    OutputFormat $format = OutputFormat::Yaml,
  ): int {
    $paragraph = $this->entityTypeManager->getStorage('paragraph')->load($id);
    if (!$paragraph instanceof ParagraphInterface) {
      throw new \InvalidArgumentException(sprintf('Paragraph %d does not exist.', $id));
    }
    if ($langcode !== '') {
      if (!$paragraph->hasTranslation($langcode)) {
        throw new \InvalidArgumentException(sprintf('Paragraph %d has no %s translation.', $id, $langcode));
      }
      $paragraph = $paragraph->getTranslation($langcode);
    }

    $mapping = $this->mapper->map($paragraph, $viewMode);
    $cache = $mapping->getCacheableMetadata();

    $format->writeProperties($output, [
      'paragraph' => $paragraph->id(),
      'bundle' => $paragraph->bundle(),
      'langcode' => $paragraph->language()->getId(),
      'view_mode' => $viewMode,
      'component' => $mapping->getComponent(),
      'template' => $mapping->getTemplate(),
      'definition_file' => $mapping->getSources()['definition'] ?? NULL,
      'component_php_file' => $mapping->getSources()['file'] ?? NULL,
      'origins' => $mapping->getOrigins(),
      'diagnostics' => $mapping->getDiagnostics(),
      'cache_tags' => $cache->getCacheTags(),
      'cache_contexts' => $cache->getCacheContexts(),
      'cache_max_age' => $cache->getCacheMaxAge(),
      'content' => $this->export($mapping->getData()),
    ]);

    return Command::SUCCESS;
  }

  /**
   * Turns a value into something an output format prints.
   *
   * @param mixed $value
   *   Any value of a mapping.
   * @param int $depth
   *   The recursion depth, to stop on deep or cyclic data.
   *
   * @return mixed
   *   Scalars, arrays and strings.
   */
  private function export(mixed $value, int $depth = 0): mixed {
    if (is_array($value)) {
      if ($depth >= 8) {
        return '[too deep]';
      }
      return array_map(fn ($item) => $this->export($item, $depth + 1), $value);
    }
    if (is_scalar($value) || $value === NULL) {
      return $value;
    }
    if ($value instanceof \Stringable) {
      return (string) $value;
    }
    return '[' . get_debug_type($value) . ']';
  }

}
