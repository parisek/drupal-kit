<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\ParagraphsI18n;

use Drupal\drupal_kit_paragraphs_i18n\ModeException;
use Drupal\drupal_kit_paragraphs_i18n\TranslationModes;
use Drupal\field\Entity\FieldConfig;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorageInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\ParagraphInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The three modes of a language, and the switch between them.
 */
#[Group('drupal_kit')]
#[RunTestsInSeparateProcesses]
final class TranslationModesKernelTest extends ParagraphsI18nKernelTestBase {

  private const CS = ['Úvod', 'Vnořený'];
  private const DE = ['Einleitung', 'Verschachtelt'];
  private const AT = ['Einleitung AT', 'Verschachtelt AT'];

  /**
   * A language gets paragraphs of its own, and nothing else changes.
   */
  public function testOwnParagraphs(): void {
    $node = $this->createPage();
    $change = $this->modes->change($node, 'de', TranslationModes::MODIFY);
    $this->assertTrue($change->changed);
    $this->assertSame(TranslationModes::SHARE, $change->from);
    $this->assertCount(2, $change->copied);
    $this->assertSame([], $change->dropped);
    // The argument stays as it is until the caller saves the result.
    $this->assertSame(TranslationModes::SHARE, $this->modes->mode($node->getTranslation('de')));

    $node = $this->saveRevision($change->node);
    $this->assertCount(0, $node->validate());
    $this->assertSame(TranslationModes::MODIFY, $this->modes->mode($node->getTranslation('de')));
    $this->assertSame([self::CS, self::DE, self::AT], $this->all($node));
    $own = $this->modes->shown($node->getTranslation('de'));
    $this->assertSame('de', $own[0]->getUntranslated()->language()->getId());
    $this->assertSame('7', $own[0]->get('field_number')->value);
    $shared = array_column($node->get(TranslationModes::SHARED)->getValue(), 'target_id');
    $this->assertSame([], array_intersect($shared, array_map(static fn ($paragraph) => $paragraph->id(), $own)));

    // Each list now changes on its own.
    $items = $node->get(TranslationModes::SHARED)->referencedEntities();
    $new = Paragraph::create(['type' => 'text', 'langcode' => 'cs', 'field_text' => 'Nový']);
    $node = $this->saveRevision($node->set(TranslationModes::SHARED, [...$items, $new]));
    $translation = $node->getTranslation('de');
    $node = $this->saveRevision($translation->set(TranslationModes::OWN, [$own[1]]));
    $this->assertSame([...self::CS, 'Nový'], $this->texts($node, 'cs'));
    $this->assertSame(['Verschachtelt'], $this->texts($node, 'de'));
    $this->assertSame(self::AT, array_slice($this->texts($node, 'at'), 0, 2));

    // The way back names what goes and what nobody translated meanwhile.
    $revision = (int) $node->getRevisionId();
    $change = $this->modes->change($node, 'de', TranslationModes::SHARE);
    $this->assertCount(1, $change->dropped);
    $this->assertSame(['Nový'], array_map(static fn ($paragraph) => $paragraph->get('field_text')->value, $change->untranslated));
    $node = $this->saveRevision($change->node);
    $this->assertSame(self::DE, array_slice($this->texts($node, 'de'), 0, 2));
    $this->assertTrue($node->getTranslation('de')->get(TranslationModes::OWN)->isEmpty());
    // The own paragraphs stay in the revisions of the page.
    $old = $this->container->get('entity_type.manager')->getStorage('node')->loadRevision($revision);
    $this->assertInstanceOf(NodeInterface::class, $old);
    $this->assertSame(['Verschachtelt'], $this->texts($old, 'de'));
  }

  /**
   * A language shows what another one shows, also its own paragraphs.
   */
  public function testParagraphsOfAnotherLanguage(): void {
    $node = $this->createPage();
    $node = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::TAKE, 'de')->node);
    $this->assertSame('de', $this->modes->source($node->getTranslation('at')));
    $this->assertSame([self::CS, self::DE, self::DE], $this->all($node));

    $node = $this->saveRevision($this->modes->change($node, 'de', TranslationModes::MODIFY)->node);
    $own = $this->modes->shown($node->getTranslation('de'));
    $node = $this->saveRevision($node->getTranslation('de')->set(TranslationModes::OWN, [$own[0]])->getUntranslated());
    $this->assertSame(['Einleitung'], $this->texts($node, 'at'));

    // A copy starts from what the language shows, here the text of de.
    $change = $this->modes->change($node, 'at', TranslationModes::MODIFY);
    $node = $this->saveRevision($change->node);
    $this->assertSame(['Einleitung'], $this->texts($node, 'at'));
    $this->assertSame('at', $this->modes->shown($node->getTranslation('at'))[0]->language()->getId());
    $this->assertNull($this->modes->source($node->getTranslation('at')));
  }

  /**
   * What is inside a paragraph comes in the language that a caller asks for.
   */
  public function testChildrenInTheSourceLanguage(): void {
    $node = $this->createPage();
    $node = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::TAKE, 'de')->node);
    $translation = $node->getTranslation('at');
    $group = $this->modes->shown($translation)[1];
    $helper = $this->container->get('drupal_kit.entity_helper');
    $current = $helper->getEntityReferenceField($group, 'paragraphs', ['return_format' => 'array']);
    $this->assertSame(['Vnořený'], array_map(static fn ($child) => $child->get('field_text')->value, $current));

    $inside = $helper->getEntityReferenceField($group, 'paragraphs', [
      'return_format' => 'array',
      'langcode' => $this->modes->source($translation),
    ]);
    $this->assertSame(['Verschachtelt'], array_map(static fn ($child) => $child->get('field_text')->value, $inside));
  }

  /**
   * The same mode again changes nothing.
   */
  public function testNoChange(): void {
    $node = $this->createPage();
    $this->assertFalse($this->modes->change($node, 'de', TranslationModes::SHARE)->changed);
    $node = $this->saveRevision($this->modes->change($node, 'de', TranslationModes::MODIFY)->node);
    $change = $this->modes->change($node, 'de', TranslationModes::MODIFY);
    $this->assertFalse($change->changed);
    $this->assertSame([], $change->copied);
  }

  /**
   * The rules of the model refuse a switch that breaks them.
   */
  public function testRefusals(): void {
    $node = $this->createPage();
    $this->assertRefused(ModeException::DEFAULT_LANGUAGE, $node, 'cs', TranslationModes::MODIFY);
    $this->assertRefused(ModeException::NO_TRANSLATION, $node, 'en', TranslationModes::MODIFY);
    $this->assertRefused(ModeException::UNKNOWN_MODE, $node, 'de', 'other');
    $this->assertRefused(ModeException::WRONG_SOURCE, $node, 'de', TranslationModes::TAKE);
    $this->assertRefused(ModeException::WRONG_SOURCE, $node, 'de', TranslationModes::TAKE, 'de');
    $this->assertRefused(ModeException::WRONG_SOURCE, $node, 'de', TranslationModes::TAKE, 'en');
    $this->assertRefused(ModeException::WRONG_SOURCE, $node, 'de', TranslationModes::MODIFY, 'cs');
    $node = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::TAKE, 'de')->node);
    // No chain of languages, from either end.
    $this->assertRefused(ModeException::TAKEN, $node, 'de', TranslationModes::TAKE, 'cs');
    $node->addTranslation('en', ['title' => 'Page']);
    $this->assertRefused(ModeException::WRONG_SOURCE, $node, 'en', TranslationModes::TAKE, 'at');

    $plain = Node::create(['type' => 'plain', 'langcode' => 'cs', 'title' => 'X']);
    $plain->addTranslation('de', ['title' => 'X']);
    $this->assertFalse($this->modes->supports($plain));
    $this->assertRefused(ModeException::NOT_SUPPORTED, $plain, 'de', TranslationModes::MODIFY);
  }

  /**
   * A draft of the language holds the old paragraphs, so the switch waits.
   */
  public function testPendingDraft(): void {
    $node = $this->createPage();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertInstanceOf(NodeStorageInterface::class, $storage);
    $draft = $storage->createRevision($node->getTranslation('de'), FALSE);
    $this->assertInstanceOf(NodeInterface::class, $draft);
    $draft->setTitle('Entwurf')->save();
    $node = $this->reload($node);
    $this->assertRefused(ModeException::PENDING_DRAFT, $node, 'de', TranslationModes::MODIFY);
    $this->assertTrue($this->modes->change($node, 'at', TranslationModes::MODIFY)->changed);
    $draft = $storage->loadRevision((int) $draft->getRevisionId());
    $this->assertInstanceOf(NodeInterface::class, $draft);
    $this->assertRefused(ModeException::PENDING_DRAFT, $draft, 'at', TranslationModes::MODIFY);
  }

  /**
   * The own list may allow fewer types than the shared one.
   */
  public function testTypeThatTheOwnListDoesNotTake(): void {
    $field = FieldConfig::loadByName('node', 'page', TranslationModes::OWN);
    $this->assertInstanceOf(FieldConfig::class, $field);
    $field->setSetting('handler_settings', ['target_bundles' => ['text' => 'text']])->save();
    $node = $this->createPage();
    $this->assertRefused(ModeException::TYPE_NOT_ALLOWED, $node, 'de', TranslationModes::MODIFY);

    // The list of types can also be a list of exceptions.
    $field->setSetting('handler_settings', ['negate' => 1, 'target_bundles' => ['other' => 'other']])->save();
    $this->assertTrue($this->modes->change($this->reload($node), 'de', TranslationModes::MODIFY)->changed);
    $field->setSetting('handler_settings', ['negate' => 1, 'target_bundles' => ['group' => 'group']])->save();
    $this->assertRefused(ModeException::TYPE_NOT_ALLOWED, $this->reload($node), 'de', TranslationModes::MODIFY);
  }

  /**
   * The copy is new at every depth, and keeps the settings of a paragraph.
   */
  public function testCopyAtEveryDepth(): void {
    $node = $this->createPage();
    [$text, $group] = $node->get(TranslationModes::SHARED)->referencedEntities();
    $text->setBehaviorSettings('style', ['color' => 'red']);
    $text->getTranslation('de')->setUnpublished();
    $text->save();
    $node = $this->saveRevision($node->set(TranslationModes::SHARED, [$text, $group]));
    $node = $this->saveRevision($this->modes->change($node, 'de', TranslationModes::MODIFY)->node);
    [$own_text, $own_group] = $this->modes->shown($node->getTranslation('de'));
    $this->assertInstanceOf(Paragraph::class, $own_text);
    $this->assertInstanceOf(Paragraph::class, $own_group);
    $this->assertSame('red', $own_text->getBehaviorSetting('style', 'color'));
    $this->assertFalse($own_text->isPublished());
    $this->assertTrue($own_group->isPublished());

    $child = $own_group->get('field_paragraphs')->entity;
    $this->assertInstanceOf(ParagraphInterface::class, $child);
    $this->assertNotSame($group->get('field_paragraphs')->target_id, $child->id());
    $child->set('field_text', 'Eigener')->save();
    $this->assertSame(self::CS, $this->texts($this->reload($node), 'cs'));
    $this->assertSame(self::AT, $this->texts($this->reload($node), 'at'));
  }

  /**
   * A paragraph type without translations shows in every language.
   */
  public function testTypeWithoutTranslations(): void {
    ParagraphsType::create(['id' => 'spacer', 'label' => 'Spacer'])->save();
    $this->addField('paragraph', 'spacer', 'field_number', 'integer', FALSE);
    $this->addField('paragraph', 'spacer', 'field_paragraphs', 'entity_reference_revisions', FALSE);
    $node = $this->createPage();
    $items = $node->get(TranslationModes::SHARED)->referencedEntities();
    $inside = Paragraph::create(['type' => 'text', 'langcode' => 'cs', 'field_text' => 'Uvnitř']);
    $inside->addTranslation('de', ['field_text' => 'Innen']);
    $spacer = Paragraph::create(['type' => 'spacer', 'field_number' => 3, 'field_paragraphs' => [$inside]]);
    $node = $this->saveRevision($node->set(TranslationModes::SHARED, [$spacer, ...$items]));
    $this->assertSame('spacer', $this->modes->shown($node->getTranslation('de'))[0]->bundle());

    $change = $this->modes->change($node, 'de', TranslationModes::MODIFY);
    $this->assertCount(3, $change->copied);
    $this->assertSame([], $change->untranslated);
    $node = $this->saveRevision($change->node);
    $own = $this->modes->shown($node->getTranslation('de'))[0];
    $this->assertSame('3', $own->get('field_number')->value);
    $child = $own->get('field_paragraphs')->entity;
    $this->assertInstanceOf(ParagraphInterface::class, $child);
    $this->assertSame('Innen', $child->get('field_text')->value);
    $change = $this->modes->change($node, 'de', TranslationModes::SHARE);
    $this->assertNotContains('spacer', array_map(static fn ($paragraph) => $paragraph->bundle(), $change->untranslated));
  }

  /**
   * The copy leaves out what the language does not have, and names it.
   */
  public function testCopyNamesWhatIsNotTranslated(): void {
    $node = $this->createPage();
    [$text, $group] = $node->get(TranslationModes::SHARED)->referencedEntities();
    $text->removeTranslation('de');
    $text->save();
    $node = $this->reload($node);
    $change = $this->modes->change($node, 'de', TranslationModes::MODIFY);
    $this->assertSame([$text->id()], array_map(static fn ($paragraph) => $paragraph->id(), $change->untranslated));
    $this->assertSame([$group->id()], array_map(static fn ($paragraph) => $paragraph->id(), $change->copied));
  }

  /**
   * Own paragraphs that the page does not show are named before they go.
   */
  public function testHiddenOwnParagraphsAreNamed(): void {
    $node = $this->createPage();
    $hidden = Paragraph::create(['type' => 'text', 'langcode' => 'de', 'field_text' => 'Vergessen']);
    $node = $this->saveRevision($node->getTranslation('de')->set(TranslationModes::OWN, [$hidden])->getUntranslated());
    $change = $this->modes->change($node, 'de', TranslationModes::MODIFY);
    $this->assertSame(['Vergessen'], array_map(static fn ($paragraph) => $paragraph->get('field_text')->value, $change->dropped));
  }

  /**
   * A language whose source is gone goes back to the shared paragraphs.
   */
  public function testSourceLanguageRemoved(): void {
    $node = $this->createPage();
    $node = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::TAKE, 'de')->node);
    $node->removeTranslation('de');
    $this->assertNull($this->modes->source($node->getTranslation('at')));
    $this->assertSame(self::AT, $this->texts($node, 'at'));
    $node = $this->saveRevision($node);
    $this->assertSame(TranslationModes::SHARE, $this->modes->mode($node->getTranslation('at')));
    $node->addTranslation('de', ['title' => 'Neu']);
    $this->assertSame(self::AT, $this->texts($this->saveRevision($node), 'at'));
  }

  /**
   * A published language does not show a source that is not published.
   */
  public function testUnpublishedSourceIsRefused(): void {
    $node = $this->createPage();
    $node->getTranslation('de')->setUnpublished();
    $node = $this->saveRevision($node);
    $this->assertRefused(ModeException::WRONG_SOURCE, $node, 'at', TranslationModes::TAKE, 'de');
    // Two languages that nobody sees yet can be prepared.
    $node->getTranslation('at')->setUnpublished();
    $node = $this->saveRevision($node);
    $node = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::TAKE, 'de')->node);
    $this->assertSame(self::DE, $this->texts($node, 'at'));
    $node->getTranslation('at')->setPublished();
    $node = $this->saveRevision($node);
    $this->assertSame(self::AT, $this->texts($node, 'at'));
  }

  /**
   * A source that is unpublished later hides, and comes back with its page.
   */
  public function testSourceIsUnpublishedLater(): void {
    $node = $this->createPage();
    $node = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::TAKE, 'de')->node);
    $this->assertNull($this->modes->hiddenSource($node->getTranslation('at')));
    $node->getTranslation('de')->setUnpublished();
    $node = $this->saveRevision($node);

    $this->assertSame(self::AT, $this->texts($node, 'at'));
    $this->assertNull($this->modes->source($node->getTranslation('at')));
    $this->assertSame('de', $this->modes->hiddenSource($node->getTranslation('at')));
    // The link stays, so the rules about a chain of languages do too.
    $this->assertRefused(ModeException::TAKEN, $node, 'de', TranslationModes::TAKE, 'cs');
    // A copy starts from what the language shows now.
    $own = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::MODIFY)->node);
    $this->assertSame(self::AT, $this->texts($own, 'at'));

    $node->getTranslation('de')->setPublished();
    $node->getTranslation('at')->set(TranslationModes::OWN, [])
      ->set(TranslationModes::MODE, TranslationModes::TAKE)
      ->set(TranslationModes::SOURCE, 'de');
    $node = $this->saveRevision($node);
    $this->assertSame(self::DE, $this->texts($node, 'at'));
  }

  /**
   * Data that the switch did not make: a list next to a lost source.
   */
  public function testLostSourceKeepsTheOwnList(): void {
    $node = $this->createPage();
    $own = Paragraph::create(['type' => 'text', 'langcode' => 'at', 'field_text' => 'Alt']);
    $node->getTranslation('at')
      ->set(TranslationModes::MODE, TranslationModes::TAKE)
      ->set(TranslationModes::SOURCE, 'en')
      ->set(TranslationModes::OWN, [$own]);
    // A sync saves what it gets.
    $node->setSyncing(TRUE);
    $node = $this->saveRevision($node);
    $this->assertSame(TranslationModes::TAKE, $this->modes->mode($node->getTranslation('at')));
    $node = $this->saveRevision($node->setTitle('Jiná'));
    $this->assertSame(TranslationModes::SHARE, $this->modes->mode($node->getTranslation('at')));
    $this->assertCount(1, $node->getTranslation('at')->get(TranslationModes::OWN));
  }

  /**
   * A shared list with items per language needs no switch.
   */
  public function testTranslatableSharedList(): void {
    $field = FieldConfig::loadByName('node', 'page', TranslationModes::SHARED);
    $this->assertInstanceOf(FieldConfig::class, $field);
    $field->setTranslatable(TRUE)->save();
    $this->assertFalse($this->modes->supports(Node::create(['type' => 'page', 'langcode' => 'cs', 'title' => 'X'])));
  }

  /**
   * A new language starts with the shared paragraphs.
   *
   * The "Add" form of content translation copies the values of the source
   * language, and that one can have paragraphs of its own.
   */
  public function testNewLanguageStartsShared(): void {
    $node = $this->createPage();
    $node = $this->saveRevision($this->modes->change($node, 'de', TranslationModes::MODIFY)->node);
    $new = $node->addTranslation('en', $node->getTranslation('de')->toArray());
    $this->assertSame(TranslationModes::SHARE, $this->modes->mode($new));
    $this->assertTrue($new->get(TranslationModes::OWN)->isEmpty());
    $this->assertSame(TranslationModes::MODIFY, $this->modes->mode($node->getTranslation('de')));

    $node = $this->reload($node);
    $node = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::TAKE, 'cs')->node);
    $new = $node->addTranslation('en', $node->getTranslation('at')->toArray());
    $this->assertTrue($new->get(TranslationModes::SOURCE)->isEmpty());
  }

  /**
   * Returns what the three languages show.
   *
   * @return list<list<string>>
   *   The texts of cs, de and at.
   */
  private function all(NodeInterface $node): array {
    return [$this->texts($node, 'cs'), $this->texts($node, 'de'), $this->texts($node, 'at')];
  }

  /**
   * Checks that a switch is refused.
   */
  private function assertRefused(string $reason, NodeInterface $node, string $langcode, string $mode, ?string $source = NULL): void {
    try {
      $this->modes->change($node, $langcode, $mode, $source);
      $this->fail("No refusal: $reason");
    }
    catch (ModeException $e) {
      $this->assertSame($reason, $e->reason);
      $this->assertStringNotContainsString('@', $e->getMessage());
    }
  }

}
