<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\ParagraphsI18n;

use Drupal\drupal_kit_paragraphs_i18n\TranslationModes;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A page in cs, de and at with one shared list of paragraphs.
 *
 * The fields have the names and settings that a site gives them: the shared
 * list is not translatable, its texts are.
 */
abstract class ParagraphsI18nKernelTestBase extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'file',
    'options',
    'language',
    'content_translation',
    'entity_reference_revisions',
    'paragraphs',
    'drupal_kit',
    'drupal_kit_paragraphs_i18n',
  ];

  /**
   * The service under test.
   */
  protected TranslationModes $modes;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('file');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'language', 'content_translation']);
    ConfigurableLanguage::createFromLangcode('cs')->save();
    ConfigurableLanguage::createFromLangcode('de')->save();
    ConfigurableLanguage::create(['id' => 'at', 'label' => 'Austrian'])->save();
    $this->config('system.site')->set('default_langcode', 'cs')->save();
    // Keep uid 1 out of the way, so no test acts as the superuser.
    $this->createUser([], 'superuser');

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    NodeType::create(['type' => 'plain', 'name' => 'Plain'])->save();
    foreach (['text' => 'Text', 'group' => 'Group'] as $id => $label) {
      ParagraphsType::create(['id' => $id, 'label' => $label])->save();
    }
    $this->addField('paragraph', 'text', 'field_text', 'string', TRUE);
    $this->addField('paragraph', 'text', 'field_number', 'integer', FALSE);
    $this->addField('paragraph', 'group', 'field_paragraphs', 'entity_reference_revisions', FALSE);
    $this->addField('node', 'page', TranslationModes::SHARED, 'entity_reference_revisions', FALSE);
    $this->addField('node', 'page', TranslationModes::OWN, 'entity_reference_revisions', TRUE);
    $this->addField('node', 'page', TranslationModes::MODE, 'list_string', TRUE);
    $this->addField('node', 'page', TranslationModes::SOURCE, 'string', TRUE);
    $manager = $this->container->get('content_translation.manager');
    $manager->setEnabled('node', 'page', TRUE);
    $manager->setEnabled('node', 'plain', TRUE);
    $manager->setEnabled('paragraph', 'text', TRUE);
    $manager->setEnabled('paragraph', 'group', TRUE);
    $this->container->get('router.builder')->rebuild();
    $this->modes = $this->container->get(TranslationModes::class);
  }

  /**
   * Adds a field to a bundle.
   */
  protected function addField(string $entity_type, string $bundle, string $name, string $type, bool $translatable): void {
    $settings = match ($type) {
      'entity_reference_revisions' => ['target_type' => 'paragraph'],
      'list_string' => ['allowed_values' => ['default' => 'Default', 'modify' => 'Own', 'source' => 'Other language']],
      default => [],
    };
    if (FieldStorageConfig::loadByName($entity_type, $name) === NULL) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => $entity_type,
        'type' => $type,
        'cardinality' => $type === 'entity_reference_revisions' ? -1 : 1,
        'settings' => $settings,
      ])->save();
    }
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'translatable' => $translatable,
      'settings' => $type === 'entity_reference_revisions' ? ['handler' => 'default:paragraph'] : [],
    ])->save();
  }

  /**
   * Creates the page: a text, and a group with a text in it.
   */
  protected function createPage(): NodeInterface {
    $texts = [];
    foreach (['Úvod' => 'Einleitung', 'Vnořený' => 'Verschachtelt'] as $cs => $de) {
      $text = Paragraph::create(['type' => 'text', 'langcode' => 'cs', 'field_text' => $cs, 'field_number' => 7]);
      $text->addTranslation('de', ['field_text' => $de]);
      $text->addTranslation('at', ['field_text' => $de . ' AT']);
      $texts[] = $text;
    }
    $group = Paragraph::create(['type' => 'group', 'langcode' => 'cs', 'field_paragraphs' => [$texts[1]]]);
    $group->addTranslation('de');
    $group->addTranslation('at');
    $node = Node::create([
      'type' => 'page',
      'langcode' => 'cs',
      'title' => 'Stránka',
      TranslationModes::SHARED => [$texts[0], $group],
    ]);
    $node->addTranslation('de', ['title' => 'Seite']);
    $node->addTranslation('at', ['title' => 'Seite AT']);
    $node->save();
    return $this->reload($node);
  }

  /**
   * Loads a node from the storage.
   */
  protected function reload(NodeInterface $node): NodeInterface {
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $loaded = $storage->load((int) $node->id());
    $this->assertInstanceOf(NodeInterface::class, $loaded);
    return $loaded;
  }

  /**
   * Saves a changed node as a new revision, and loads it again.
   */
  protected function saveRevision(NodeInterface $node): NodeInterface {
    $node->setNewRevision(TRUE);
    $node->save();
    return $this->reload($node);
  }

  /**
   * Returns the texts that a language shows, at every depth, in order.
   *
   * @return list<string>
   *   The texts.
   */
  protected function texts(NodeInterface $node, string $langcode): array {
    $texts = [];
    $collect = function (array $paragraphs, string $language) use (&$collect, &$texts): void {
      foreach ($paragraphs as $paragraph) {
        $this->assertInstanceOf(ParagraphInterface::class, $paragraph);
        if ($paragraph->hasField('field_text')) {
          $texts[] = (string) $paragraph->get('field_text')->value;
          continue;
        }
        $children = $paragraph->get('field_paragraphs')->referencedEntities();
        $collect(array_map(static fn (ParagraphInterface $child) => $child->hasTranslation($language) ? $child->getTranslation($language) : $child, $children), $language);
      }
    };
    $translation = $node->getTranslation($langcode);
    $collect($this->modes->shown($translation), $this->modes->source($translation) ?? $langcode);
    return $texts;
  }

}
