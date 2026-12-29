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
  }

  /**
   * The own list may allow fewer types than the shared one.
   */
  public function testTypeThatTheOwnListDoesNotTake(): void {
    $field = FieldConfig::loadByName('node', 'page', TranslationModes::OWN);
    $this->assertInstanceOf(FieldConfig::class, $field);
    $field->setSetting('handler_settings', ['target_bundles' => ['text' => 'text']])->save();
    $this->assertRefused(ModeException::TYPE_NOT_ALLOWED, $this->createPage(), 'de', TranslationModes::MODIFY);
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
