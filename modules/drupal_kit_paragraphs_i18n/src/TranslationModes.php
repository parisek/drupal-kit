<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs_i18n;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Decides which paragraphs a language of a page shows, and switches that.
 *
 * The languages of a page share one list, field_paragraphs. Three
 * translatable fields let one language leave it: a mode, a list of its own
 * and the language to take the paragraphs from. The page stays one node, so
 * its languages stay linked in every mode.
 *
 * A renderer asks shown(). The admin form and any other caller switch with
 * change(), which saves nothing: a preview and the real switch run the same
 * code.
 */
final class TranslationModes {

  /**
   * The list that the languages share.
   */
  public const SHARED = 'field_paragraphs';

  /**
   * The list of one language.
   */
  public const OWN = 'field_paragraphs_i18n';

  /**
   * The field with the mode.
   */
  public const MODE = 'field_paragraphs_i18n_type';

  /**
   * The field with the language to take the paragraphs from.
   */
  public const SOURCE = 'field_paragraphs_i18n_source';

  /**
   * The language shows its translation of the shared paragraphs.
   */
  public const SHARE = 'default';

  /**
   * The language shows paragraphs of its own.
   */
  public const MODIFY = 'modify';

  /**
   * The language shows what another language shows.
   */
  public const TAKE = 'source';

  /**
   * The field types whose value is a text that someone translates.
   */
  private const TEXT_TYPES = ['string', 'string_long', 'text', 'text_long', 'text_with_summary'];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Says whether the content type has the fields of the model.
   */
  public function supports(NodeInterface $node): bool {
    foreach ([self::OWN, self::MODE] as $name) {
      if (!$node->hasField($name) || !$node->getFieldDefinition($name)?->isTranslatable()) {
        return FALSE;
      }
    }
    // In a translatable shared list each language has its own items already.
    return $node->hasField(self::SHARED) && !$node->getFieldDefinition(self::SHARED)?->isTranslatable();
  }

  /**
   * Returns the modes that the content type offers.
   *
   * @return list<string>
   *   The modes; empty without the model.
   */
  public function modes(NodeInterface $node): array {
    if (!$this->supports($node)) {
      return [];
    }
    $source = $node->hasField(self::SOURCE) && $node->getFieldDefinition(self::SOURCE)?->isTranslatable();
    return $source ? [self::SHARE, self::MODIFY, self::TAKE] : [self::SHARE, self::MODIFY];
  }

  /**
   * Returns the mode of a language.
   *
   * @param \Drupal\node\NodeInterface $translation
   *   The node in the language to read.
   */
  public function mode(NodeInterface $translation): string {
    // The shared list belongs to the default language, so it cannot leave it.
    if ($translation->isDefaultTranslation() || !$this->supports($translation)) {
      return self::SHARE;
    }
    $mode = self::value($translation, self::MODE);
    return in_array($mode, $this->modes($translation), TRUE) ? $mode : self::SHARE;
  }

  /**
   * Returns the language that a language takes its paragraphs from.
   *
   * @return string|null
   *   The language code; NULL in the other modes, when the page does not have
   *   that language any more, and when hiddenSource() names it. The language
   *   then shows the shared paragraphs.
   */
  public function source(NodeInterface $translation): ?string {
    $source = $this->storedSource($translation);
    return $source !== NULL && self::maySee($translation, $source) ? $source : NULL;
  }

  /**
   * Returns the source that a language does not show, because it may not.
   *
   * A published language does not show a source that is not published. The
   * link stays, and works again when the source is published. All languages
   * are one node, so its cache tag covers both changes.
   *
   * @return string|null
   *   The language code, or NULL when nothing is hidden.
   */
  public function hiddenSource(NodeInterface $translation): ?string {
    $source = $this->storedSource($translation);
    return $source !== NULL && !self::maySee($translation, $source) ? $source : NULL;
  }

  /**
   * Returns the paragraphs that a language shows, each in its language.
   *
   * @param \Drupal\node\NodeInterface $translation
   *   The node in the language to show.
   *
   * @return list<\Drupal\paragraphs\ParagraphInterface>
   *   The paragraphs of the top level, also the unpublished ones. A paragraph
   *   without a translation is left out, unless its type has no translations:
   *   that one shows as it is. Show what is inside a paragraph in the language
   *   of source(), or in the one of the page when that is NULL.
   */
  public function shown(NodeInterface $translation): array {
    $shown = $this->shownList($translation);
    return self::translated($shown['paragraphs'], $shown['langcode']);
  }

  /**
   * Prepares the switch of a language to a mode.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The default revision of the node. It does not change.
   * @param string $langcode
   *   The language to switch.
   * @param string $mode
   *   SHARE, MODIFY or TAKE.
   * @param string|null $source
   *   The language to take the paragraphs from, only for TAKE.
   *
   * @return \Drupal\drupal_kit_paragraphs_i18n\ModeChange
   *   What changes. The caller checks access: "update" on the language, and
   *   "view" on the language whose paragraphs it takes or copies. It saves the
   *   node in it as a new revision, so that the old state stays reachable.
   *
   * @throws \Drupal\drupal_kit_paragraphs_i18n\ModeException
   *   When the model does not allow the switch.
   */
  public function change(NodeInterface $node, string $langcode, string $mode, ?string $source = NULL): ModeChange {
    $this->check($node, $langcode, $mode, $source);
    $node = clone $node;
    $translation = $node->getTranslation($langcode);
    $from = $this->mode($translation);
    if ($from === $mode && $this->source($translation) === $source) {
      return new ModeChange($node, $langcode, $from, $mode, $source, FALSE);
    }

    $copied = $untranslated = [];
    // Also a list that the language does not show now: the switch empties it.
    $dropped = self::items($translation, self::OWN);
    if ($mode === self::MODIFY) {
      $shown = $this->shownList($translation);
      $copied = self::translated($shown['paragraphs'], $shown['langcode']);
      $this->checkTypes($translation, $copied);
      $untranslated = self::missing($shown['paragraphs'], $shown['langcode']);
      $translation->set(self::OWN, array_map(fn (ParagraphInterface $paragraph) => $this->copy($paragraph, $shown['langcode'], $langcode), $copied));
    }
    else {
      $translation->set(self::OWN, []);
    }
    if ($mode === self::SHARE) {
      $untranslated = self::untranslated(self::items($node, self::SHARED), $langcode);
    }
    $translation->set(self::MODE, $mode);
    if ($translation->hasField(self::SOURCE)) {
      $translation->set(self::SOURCE, $source);
    }
    return new ModeChange($node, $langcode, $from, $mode, $source, TRUE, $copied, $dropped, $untranslated);
  }

  /**
   * Links a language to the shared paragraphs, without any check.
   *
   * For a new language: it starts with a copy of the values of another one,
   * and two languages must not hold the same own paragraphs.
   */
  public function reset(NodeInterface $translation): void {
    if ($translation->isDefaultTranslation() || !$this->supports($translation)) {
      return;
    }
    $translation->set(self::MODE, self::SHARE)->set(self::OWN, []);
    if ($translation->hasField(self::SOURCE)) {
      $translation->set(self::SOURCE, NULL);
    }
  }

  /**
   * Links the languages again whose source is not a language of the page.
   *
   * Without this they would take from it again when someone adds it back. An
   * own list stays: a switch leaves none here, so it is data of the site.
   */
  public function resetLostSources(NodeInterface $node): void {
    foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
      $translation = $node->getTranslation($langcode);
      if ($this->mode($translation) === self::TAKE && $this->storedSource($translation) === NULL) {
        $translation->set(self::MODE, self::SHARE)->set(self::SOURCE, NULL);
      }
    }
  }

  /**
   * Returns the source that the field names, when the page has it.
   */
  private function storedSource(NodeInterface $translation): ?string {
    if ($this->mode($translation) !== self::TAKE) {
      return NULL;
    }
    $source = self::value($translation, self::SOURCE);
    return $source !== NULL && $translation->hasTranslation($source) ? $source : NULL;
  }

  /**
   * Says whether a language may show the paragraphs of another one.
   */
  private static function maySee(NodeInterface $translation, string $source): bool {
    return !$translation->isPublished() || $translation->getTranslation($source)->isPublished();
  }

  /**
   * Refuses a switch that breaks a rule of the model.
   */
  private function check(NodeInterface $node, string $langcode, string $mode, ?string $source): void {
    if (!$this->supports($node)) {
      throw new ModeException(ModeException::NOT_SUPPORTED, new TranslatableMarkup('This content type has no fields for paragraphs per language.'));
    }
    if (!in_array($mode, $this->modes($node), TRUE)) {
      throw new ModeException(ModeException::UNKNOWN_MODE, new TranslatableMarkup('This content type does not offer the mode %mode.', ['%mode' => $mode]));
    }
    if (!$node->hasTranslation($langcode)) {
      throw new ModeException(ModeException::NO_TRANSLATION, new TranslatableMarkup('This page has no translation in the language %langcode.', ['%langcode' => $langcode]));
    }
    if ($node->getTranslation($langcode)->isDefaultTranslation()) {
      throw new ModeException(ModeException::DEFAULT_LANGUAGE, new TranslatableMarkup('The shared paragraphs belong to the default language of the page, so it cannot leave them.'));
    }
    $this->checkSource($node, $langcode, $mode, $source);
    if (!$node->isNew() && $this->hasDraft($node, $langcode)) {
      throw new ModeException(ModeException::PENDING_DRAFT, new TranslatableMarkup('This language has a draft that is not published. Publish it or discard it first, because it holds the old paragraphs.'));
    }
  }

  /**
   * Refuses a source that is missing, hidden, or makes a chain of languages.
   */
  private function checkSource(NodeInterface $node, string $langcode, string $mode, ?string $source): void {
    if ($mode !== self::TAKE) {
      if ($source !== NULL) {
        throw new ModeException(ModeException::WRONG_SOURCE, new TranslatableMarkup('Only a language that shows the paragraphs of another language has a source.'));
      }
      return;
    }
    if ($source === NULL || $source === $langcode || !$node->hasTranslation($source)) {
      throw new ModeException(ModeException::WRONG_SOURCE, new TranslatableMarkup('Choose another language of this page to take the paragraphs from.'));
    }
    if (!self::maySee($node->getTranslation($langcode), $source)) {
      throw new ModeException(ModeException::WRONG_SOURCE, new TranslatableMarkup('The language %langcode is not published, and a published language cannot show its paragraphs. Publish it first.', ['%langcode' => $source]));
    }
    if ($this->mode($node->getTranslation($source)) === self::TAKE) {
      throw new ModeException(ModeException::WRONG_SOURCE, new TranslatableMarkup('The language %langcode shows the paragraphs of another language itself. Choose that one.', ['%langcode' => $source]));
    }
    foreach (array_keys($node->getTranslationLanguages()) as $other) {
      if ($other !== $langcode && $this->storedSource($node->getTranslation($other)) === $langcode) {
        throw new ModeException(ModeException::TAKEN, new TranslatableMarkup('The language %langcode shows the paragraphs of this language. Switch it first.', ['%langcode' => $other]));
      }
    }
  }

  /**
   * Refuses a copy when the own list does not take a paragraph type.
   *
   * @param \Drupal\node\NodeInterface $translation
   *   The node in the language that gets the copy.
   * @param list<\Drupal\paragraphs\ParagraphInterface> $paragraphs
   *   The paragraphs to copy.
   */
  private function checkTypes(NodeInterface $translation, array $paragraphs): void {
    $settings = $translation->getFieldDefinition(self::OWN)?->getSetting('handler_settings') ?? [];
    $listed = $settings['target_bundles'] ?? [];
    if (!$listed) {
      return;
    }
    foreach ($paragraphs as $paragraph) {
      // Paragraphs can turn the list of types into a list of exceptions.
      if (in_array($paragraph->bundle(), $listed, TRUE) === !empty($settings['negate'])) {
        throw new ModeException(ModeException::TYPE_NOT_ALLOWED, new TranslatableMarkup('The own paragraphs of a language do not allow the paragraph type %type. Allow it in the settings of the field %field.', [
          '%type' => $paragraph->bundle(),
          '%field' => self::OWN,
        ]));
      }
    }
  }

  /**
   * Says whether a language has a change that is not published.
   */
  private function hasDraft(NodeInterface $node, string $langcode): bool {
    if (!$node->isDefaultRevision()) {
      return TRUE;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    if (!$storage instanceof RevisionableStorageInterface || !method_exists($storage, 'getLatestTranslationAffectedRevisionId')) {
      return FALSE;
    }
    $id = $storage->getLatestTranslationAffectedRevisionId((int) $node->id(), $langcode);
    $latest = $id === NULL ? NULL : $storage->loadRevision($id);
    return $latest instanceof NodeInterface && !$latest->wasDefaultRevision();
  }

  /**
   * Returns the list that a language shows, and the language to show it in.
   *
   * @return array{paragraphs: list<\Drupal\paragraphs\ParagraphInterface>, langcode: string}
   *   The paragraphs as stored, not yet in that language.
   */
  private function shownList(NodeInterface $translation): array {
    $source = $this->source($translation);
    if ($source !== NULL) {
      $translation = $translation->getTranslation($source);
    }
    return [
      'paragraphs' => self::items($translation, $this->mode($translation) === self::MODIFY ? self::OWN : self::SHARED),
      'langcode' => $translation->language()->getId(),
    ];
  }

  /**
   * Copies a paragraph and everything in it into one language.
   *
   * @param \Drupal\paragraphs\ParagraphInterface $paragraph
   *   The paragraph, in the language to copy from when it has that one.
   * @param string $from
   *   The language to copy from.
   * @param string $langcode
   *   The language of the copy.
   */
  private function copy(ParagraphInterface $paragraph, string $from, string $langcode): ParagraphInterface {
    $copy = $this->entityTypeManager->getStorage('paragraph')->create([
      'type' => $paragraph->bundle(),
      'langcode' => $langcode,
      'status' => $paragraph->isPublished(),
    ]);
    assert($copy instanceof ParagraphInterface);
    $copy->setAllBehaviorSettings($paragraph->getAllBehaviorSettings());
    foreach ($paragraph->getFieldDefinitions() as $name => $definition) {
      if (!$definition instanceof FieldConfigInterface) {
        continue;
      }
      $copy->set($name, self::holdsParagraphs($paragraph, $name)
        ? array_map(fn (ParagraphInterface $child) => $this->copy($child, $from, $langcode), self::translated(self::items($paragraph, $name), $from))
        : $paragraph->get($name)->getValue());
    }
    return $copy;
  }

  /**
   * Returns the paragraphs that a language can show, in that language.
   *
   * A type without translations has one text for all languages, so it stays.
   *
   * @param list<\Drupal\paragraphs\ParagraphInterface> $paragraphs
   *   The paragraphs.
   * @param string $langcode
   *   The language.
   *
   * @return list<\Drupal\paragraphs\ParagraphInterface>
   *   The translations, and the paragraphs that cannot have one.
   */
  private static function translated(array $paragraphs, string $langcode): array {
    $translated = [];
    foreach ($paragraphs as $paragraph) {
      if ($paragraph->hasTranslation($langcode)) {
        $translated[] = $paragraph->getTranslation($langcode);
      }
      elseif (!$paragraph->isTranslatable()) {
        $translated[] = $paragraph;
      }
    }
    return $translated;
  }

  /**
   * Returns the paragraphs at any depth that lack a translation.
   *
   * @param list<\Drupal\paragraphs\ParagraphInterface> $paragraphs
   *   The paragraphs.
   * @param string $langcode
   *   The language.
   *
   * @return list<\Drupal\paragraphs\ParagraphInterface>
   *   The paragraphs without it. What is inside one of them is not listed.
   */
  private static function missing(array $paragraphs, string $langcode): array {
    $missing = [];
    foreach ($paragraphs as $paragraph) {
      $missing = $paragraph->hasTranslation($langcode) || !$paragraph->isTranslatable()
        ? [...$missing, ...self::missing(self::children($paragraph), $langcode)]
        : [...$missing, $paragraph];
    }
    return $missing;
  }

  /**
   * Returns the paragraphs at any depth that nobody translated.
   *
   * Entity Reference Revisions gives each new shared paragraph a translation
   * with the text of the default language as soon as the page is saved. So a
   * translation that exists proves nothing: its texts must differ.
   *
   * @param list<\Drupal\paragraphs\ParagraphInterface> $paragraphs
   *   The paragraphs.
   * @param string $langcode
   *   The language.
   *
   * @return list<\Drupal\paragraphs\ParagraphInterface>
   *   The paragraphs without a translation, or with the same texts.
   */
  private static function untranslated(array $paragraphs, string $langcode): array {
    $found = [];
    foreach ($paragraphs as $paragraph) {
      $translatable = $paragraph->isTranslatable();
      if ($translatable && !$paragraph->hasTranslation($langcode)) {
        $found[] = $paragraph;
        continue;
      }
      if ($translatable && self::hasSameTexts($paragraph->getUntranslated(), $paragraph->getTranslation($langcode))) {
        $found[] = $paragraph;
      }
      $found = [...$found, ...self::untranslated(self::children($paragraph), $langcode)];
    }
    return $found;
  }

  /**
   * Says whether a paragraph has texts and all are those of the original.
   */
  private static function hasSameTexts(ParagraphInterface $original, ParagraphInterface $translation): bool {
    $has_text = FALSE;
    foreach ($original->getFieldDefinitions() as $name => $definition) {
      if (!$definition instanceof FieldConfigInterface || !$definition->isTranslatable() || !in_array($definition->getType(), self::TEXT_TYPES, TRUE)) {
        continue;
      }
      if (!$original->get($name)->equals($translation->get($name))) {
        return FALSE;
      }
      $has_text = $has_text || !$original->get($name)->isEmpty();
    }
    return $has_text;
  }

  /**
   * Returns the paragraphs inside a paragraph.
   *
   * @return list<\Drupal\paragraphs\ParagraphInterface>
   *   The paragraphs of all its fields.
   */
  private static function children(ParagraphInterface $paragraph): array {
    $children = [];
    foreach (array_keys($paragraph->getFieldDefinitions()) as $name) {
      if (self::holdsParagraphs($paragraph, $name)) {
        $children = [...$children, ...self::items($paragraph, $name)];
      }
    }
    return $children;
  }

  /**
   * Says whether a field owns paragraphs.
   */
  private static function holdsParagraphs(ParagraphInterface $paragraph, string $field): bool {
    $definition = $paragraph->getFieldDefinition($field);
    return $definition?->getType() === 'entity_reference_revisions' && $definition->getSetting('target_type') === 'paragraph';
  }

  /**
   * Returns the paragraphs of a field, in the revisions that it names.
   *
   * @return list<\Drupal\paragraphs\ParagraphInterface>
   *   The paragraphs.
   */
  private static function items(ContentEntityInterface $host, string $field): array {
    $paragraphs = [];
    foreach ($host->get($field) as $item) {
      $paragraph = $item->get('entity')->getValue();
      if ($paragraph instanceof ParagraphInterface) {
        $paragraphs[] = $paragraph;
      }
    }
    return $paragraphs;
  }

  /**
   * Returns the main value of a field of one item, or NULL.
   */
  private static function value(NodeInterface $translation, string $field): ?string {
    // Read as an array: a site can store the source in a field type whose
    // main property is computed.
    $value = $translation->hasField($field) ? ($translation->get($field)->getValue()[0]['value'] ?? NULL) : NULL;
    return is_string($value) && $value !== '' ? $value : NULL;
  }

}
