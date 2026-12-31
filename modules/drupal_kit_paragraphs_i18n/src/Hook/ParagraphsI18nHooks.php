<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs_i18n\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\drupal_kit_paragraphs_i18n\TranslationModes;
use Drupal\node\NodeInterface;

/**
 * Hook implementations for the paragraphs per language.
 */
final class ParagraphsI18nHooks {

  public function __construct(
    private readonly TranslationModes $modes,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_translation_create() for nodes.
   */
  #[Hook('node_translation_create')]
  public function nodeTranslationCreate(EntityInterface $translation): void {
    if ($translation instanceof NodeInterface) {
      $this->modes->reset($translation);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_presave() for nodes.
   */
  #[Hook('node_presave')]
  public function nodePresave(NodeInterface $node): void {
    if (!$node->isSyncing()) {
      $this->modes->resetLostSources($node);
    }
  }

}
