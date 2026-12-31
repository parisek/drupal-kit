<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs_i18n;

use Drupal\node\NodeInterface;

/**
 * What a switch of the mode does, before anything is saved.
 *
 * A preview shows it, and the caller saves $node to make it real.
 */
final readonly class ModeChange {

  /**
   * Constructs a change.
   *
   * @param \Drupal\node\NodeInterface $node
   *   A copy of the node with the change in it, not saved.
   * @param string $langcode
   *   The language that changes.
   * @param string $from
   *   The mode now.
   * @param string $to
   *   The mode after the change.
   * @param string|null $source
   *   The language whose paragraphs show after the change, for
   *   TranslationModes::TAKE.
   * @param bool $changed
   *   FALSE when the language already is as asked.
   * @param list<\Drupal\paragraphs\ParagraphInterface> $copied
   *   The shown paragraphs that the own list starts with, top level only.
   * @param list<\Drupal\paragraphs\ParagraphInterface> $dropped
   *   The own paragraphs that the language loses. They stay in the revisions.
   * @param list<\Drupal\paragraphs\ParagraphInterface> $untranslated
   *   Paragraphs at any depth without a translation for this language: they
   *   show the text of the default language, or nothing.
   */
  public function __construct(
    public NodeInterface $node,
    public string $langcode,
    public string $from,
    public string $to,
    public ?string $source,
    public bool $changed,
    public array $copied = [],
    public array $dropped = [],
    public array $untranslated = [],
  ) {}

}
