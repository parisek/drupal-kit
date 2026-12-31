<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs_i18n\Plugin\Field\FieldWidget;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\drupal_kit_paragraphs_i18n\TranslationModes;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Plugin\Field\FieldWidget\ParagraphsWidget;

/**
 * Edits the own paragraphs of a language.
 *
 * The widget of Paragraphs offers no add, remove or drag in a translation,
 * because it expects one list for all languages. The own list belongs to the
 * language that is edited, so nothing in it is a translation.
 */
#[FieldWidget(
  id: 'drupal_kit_own_paragraphs',
  label: new TranslatableMarkup('Own paragraphs of a language'),
  description: new TranslatableMarkup('Paragraphs that only one language has. Editors can add and remove them in a translation.'),
  field_types: ['entity_reference_revisions'],
)]
final class OwnParagraphsWidget extends ParagraphsWidget {

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getName() === TranslationModes::OWN && parent::isApplicable($field_definition);
  }

  /**
   * {@inheritdoc}
   *
   * Only a language with the own paragraphs shows them, so only it gets the
   * widget. The page "Paragraphs per language" gives a language that mode.
   */
  public function form(FieldItemListInterface $items, array &$form, FormStateInterface $form_state, $get_delta = NULL) {
    $elements = parent::form($items, $form, $form_state, $get_delta);
    $host = $items->getEntity();
    if ($host instanceof NodeInterface && !in_array('default_value_input', $form['#parents'], TRUE)) {
      $elements['widget']['#access'] = \Drupal::service(TranslationModes::class)->mode($host) === TranslationModes::MODIFY;
    }
    return $elements;
  }

  /**
   * {@inheritdoc}
   */
  protected function initIsTranslating(FormStateInterface $form_state, ContentEntityInterface $host): void {
    $this->isTranslating = FALSE;
  }

}
