<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\ParagraphsI18n;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\drupal_kit_paragraphs_i18n\Controller\ModeOverview;
use Drupal\drupal_kit_paragraphs_i18n\Form\SwitchModeForm;
use Drupal\drupal_kit_paragraphs_i18n\Plugin\Field\FieldWidget\OwnParagraphsWidget;
use Drupal\drupal_kit_paragraphs_i18n\TranslationModes;
use Drupal\field\Entity\FieldConfig;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The admin pages of the switch, and the widget of the own list.
 */
#[Group('drupal_kit')]
#[RunTestsInSeparateProcesses]
final class SwitchModeFormKernelTest extends ParagraphsI18nKernelTestBase {

  use ContentModerationTestTrait;

  private const EDITOR = ['access content', 'edit any page content'];
  private const CS = ['Úvod', 'Vnořený'];

  /**
   * The user who may switch.
   */
  private UserInterface $editor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->editor = $this->createUser(self::EDITOR, 'editor');
    $this->container->get('current_user')->setAccount($this->editor);
  }

  /**
   * Who may edit the page gets the pages, and nobody else.
   */
  public function testAccess(): void {
    $node = $this->createPage();
    $this->assertAccess([TRUE, TRUE, FALSE], $node, $this->editor);
    $this->assertAccess([FALSE, FALSE, FALSE], $node, $this->createUser(['access content'], 'reader'));
    // One language gives nothing to switch, and neither does a type without
    // the fields.
    foreach (['de', 'at'] as $langcode) {
      $node->removeTranslation($langcode);
    }
    $overview = ModeOverview::create($this->container);
    $this->assertFalse($overview->access($this->saveRevision($node), $this->editor)->isAllowed());
    $plain = Node::create(['type' => 'plain', 'langcode' => 'cs', 'title' => 'X']);
    $plain->addTranslation('de', ['title' => 'X']);
    $plain->save();
    $this->assertFalse($overview->access($plain, $this->editor)->isAllowed());
  }

  /**
   * Who may edit only one language gets the list in every language.
   */
  public function testAccessToOneLanguage(): void {
    $this->enableModules(['drupal_kit_paragraphs_i18n_test']);
    $node = $this->createPage();
    $this->container->get('state')->set('drupal_kit_paragraphs_i18n_test.denied', ['cs', 'at']);
    $this->assertAccess([TRUE, TRUE, FALSE], $node, $this->editor);
    $this->container->get('state')->set('drupal_kit_paragraphs_i18n_test.denied', ['cs', 'de', 'at']);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->assertAccess([FALSE, FALSE, FALSE], $node, $this->editor);
  }

  /**
   * The list says what each language shows.
   */
  public function testOverview(): void {
    $node = $this->createPage();
    $node = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::TAKE, 'de')->node);
    $node = $this->saveRevision($this->modes->change($node, 'de', TranslationModes::MODIFY)->node);
    $html = $this->request('/node/' . $node->id() . '/paragraph-languages');
    $this->assertStringContainsString('Own paragraphs', $html);
    $this->assertStringContainsString('Paragraphs of the language de', $html);
    $this->assertStringContainsString('/node/' . $node->id() . '/paragraph-languages/de', $html);
    $this->assertStringNotContainsString('/node/' . $node->id() . '/paragraph-languages/cs', $html);
    $build = ModeOverview::create($this->container)->build($node);
    $this->assertSame($node->getCacheTags(), $build['#cache']['tags']);
    $this->assertSame(['user'], $build['#cache']['contexts']);
  }

  /**
   * The first step saves nothing, the second one saves a new revision.
   */
  public function testPreviewAndSwitch(): void {
    // The summary of a paragraph reads the fields of its form.
    $this->container->get('entity_display.repository')->getFormDisplay('paragraph', 'text')
      ->setComponent('field_text', ['type' => 'string_textfield'])
      ->save();
    $node = $this->createPage();
    $state = $this->submit($node, new FormState(), 'Show what changes', ['mode' => TranslationModes::MODIFY]);
    $this->assertSame([], $state->getErrors());
    $form = $this->preview($node, $state);
    $this->assertCount(2, $form['copied']['#items']);
    $this->assertStringContainsString('Einleitung', $form['copied']['#items'][0]);
    $this->assertSame($node->getRevisionId(), $this->reload($node)->getRevisionId());

    $state = $this->submit($node, $state, 'Switch paragraphs', []);
    $this->assertSame([], $state->getErrors());
    $saved = $this->reload($node);
    $this->assertNotSame($node->getRevisionId(), $saved->getRevisionId());
    $this->assertSame(TranslationModes::MODIFY, $this->modes->mode($saved->getTranslation('de')));
    $this->assertSame((int) $this->editor->id(), (int) $saved->getRevisionUserId());
    $this->assertNotEmpty($saved->getTranslation('de')->getRevisionLogMessage());
  }

  /**
   * A refusal and a switch without an effect stay on the first step.
   */
  public function testRefusal(): void {
    $node = $this->createPage();
    $state = $this->submit($node, new FormState(), 'Show what changes', ['mode' => TranslationModes::SHARE]);
    $this->assertArrayHasKey('mode', $state->getErrors());
    $node = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::TAKE, 'de')->node);
    $state = $this->submit($node, new FormState(), 'Show what changes', [
      'mode' => TranslationModes::TAKE,
      'source' => 'cs',
    ]);
    $this->assertArrayHasKey('mode', $state->getErrors());
  }

  /**
   * A source that the user may not view gives its paragraphs in no mode.
   */
  public function testSourceThatTheUserMayNotView(): void {
    $this->enableModules(['drupal_kit_paragraphs_i18n_test']);
    $node = $this->createPage();
    $take = ['mode' => TranslationModes::TAKE, 'source' => 'at'];
    $state = $this->submit($node, new FormState(), 'Show what changes', $take);
    $this->assertSame([], $state->getErrors());
    $this->assertArrayHasKey('submit', $this->preview($node, $state)['actions']);

    $this->hide(['at']);
    $refused = $this->submit($node, new FormState(), 'Show what changes', $take);
    $this->assertStringContainsString('at', (string) $refused->getErrors()['source']);
    // The right can go while the preview is open.
    $form = $this->preview($node, $state);
    $this->assertArrayHasKey('refused', $form);
    $this->assertArrayNotHasKey('submit', $form['actions']);
    // A browser can still send the button of the form that it has.
    $sent = (new FormState())->setStorage($state->getStorage());
    SwitchModeForm::create($this->container)->validateSwitch($form, $sent);
    $this->assertNotSame([], $sent->getErrors());

    // A copy of what the language shows would carry the hidden texts too.
    $node = $this->saveRevision($this->modes->change($node, 'de', TranslationModes::TAKE, 'at')->node);
    $modify = ['mode' => TranslationModes::MODIFY];
    $this->assertArrayHasKey('mode', $this->submit($node, new FormState(), 'Show what changes', $modify)->getErrors());
    $this->assertSame([], $this->submit($node, new FormState(), 'Show what changes', ['mode' => TranslationModes::SHARE])->getErrors());
    $this->hide([]);
    $this->assertSame([], $this->submit($node, new FormState(), 'Show what changes', $modify)->getErrors());
  }

  /**
   * An unpublished source is refused, and the pages say why it does not show.
   */
  public function testUnpublishedSource(): void {
    $node = $this->createPage();
    $taken = $this->saveRevision($this->modes->change($node, 'de', TranslationModes::TAKE, 'at')->node);
    $taken->getTranslation('at')->setUnpublished();
    $node = $this->saveRevision($taken);

    $html = $this->request('/node/' . $node->id() . '/paragraph-languages');
    $this->assertStringContainsString('Shared paragraphs, because the language at is not published', $html);
    $form = $this->preview($node, new FormState());
    $this->assertStringContainsString('at', (string) $form['hidden_source']['#markup']);

    $state = $this->submit($node, new FormState(), 'Show what changes', [
      'mode' => TranslationModes::TAKE,
      'source' => 'at',
    ]);
    $this->assertStringContainsString('not published', (string) $state->getErrors()['source']);
  }

  /**
   * A change between the two steps stops the switch.
   */
  public function testChangeBetweenTheSteps(): void {
    $node = $this->createPage();
    $state = $this->submit($node, new FormState(), 'Show what changes', ['mode' => TranslationModes::MODIFY]);
    $changed = $this->saveRevision($node->setTitle('Jiná'));
    $state = $this->submit($changed, $state, 'Switch paragraphs', []);
    $this->assertNotSame([], $state->getErrors());
    $this->assertSame(TranslationModes::SHARE, $this->modes->mode($this->reload($node)->getTranslation('de')));
  }

  /**
   * The preview is of one state, also when a save makes no new revision.
   */
  public function testChangeWithoutNewRevision(): void {
    $node = $this->createPage();
    $node = $this->saveRevision($this->modes->change($node, 'de', TranslationModes::MODIFY)->node);
    $state = $this->submit($node, new FormState(), 'Show what changes', ['mode' => TranslationModes::SHARE]);
    $own = $node->getTranslation('de')->get(TranslationModes::OWN)->referencedEntities();
    $new = Paragraph::create(['type' => 'text', 'langcode' => 'de', 'field_text' => 'Drei']);
    $node->getTranslation('de')->set(TranslationModes::OWN, [...$own, $new])->save();
    $node = $this->reload($node);
    $state = $this->submit($node, $state, 'Switch paragraphs', []);
    $this->assertNotSame([], $state->getErrors());
    $this->assertSame(TranslationModes::MODIFY, $this->modes->mode($this->reload($node)->getTranslation('de')));
  }

  /**
   * The preview names what goes, and only the type of a hidden paragraph.
   */
  public function testPreviewLists(): void {
    $this->container->get('entity_display.repository')->getFormDisplay('paragraph', 'text')
      ->setComponent('field_text', ['type' => 'string_textfield'])
      ->save();
    $node = $this->createPage();
    $node = $this->saveRevision($this->modes->change($node, 'de', TranslationModes::MODIFY)->node);
    $own = $this->modes->shown($node->getTranslation('de'))[0];
    $this->assertInstanceOf(Paragraph::class, $own);
    $own->setUnpublished()->save();
    [$text] = $node->get(TranslationModes::SHARED)->referencedEntities();
    $text->removeTranslation('de');
    $text->save();
    $node = $this->reload($node);
    $state = $this->submit($node, new FormState(), 'Show what changes', ['mode' => TranslationModes::SHARE]);
    $this->assertSame([], $state->getErrors());
    $form = $this->preview($node, $state);
    $this->assertSame('Text', $form['dropped']['#items'][0]);
    $this->assertCount(2, $form['dropped']['#items']);
    $this->assertSame(['Text: Úvod'], $form['untranslated']['#items']);

    // The page can change while the preview is open.
    $node = $this->saveRevision($this->modes->change($node, 'at', TranslationModes::TAKE, 'de')->node);
    $state->set('preview', ['mode' => TranslationModes::TAKE, 'source' => 'cs'] + $state->get('preview'));
    $form = $this->preview($node, $state);
    $this->assertArrayHasKey('refused', $form);
    $this->assertArrayNotHasKey('submit', $form['actions']);
  }

  /**
   * A page that is not valid says which fields are wrong.
   */
  public function testInvalidPage(): void {
    $node = $this->createPage();
    foreach (['field_first' => 'First', 'field_second' => 'Second'] as $name => $label) {
      $this->addField('node', 'page', $name, 'string', TRUE);
      $field = FieldConfig::loadByName('node', 'page', $name);
      $this->assertInstanceOf(FieldConfig::class, $field);
      $field->setRequired(TRUE)->setLabel($label)->save();
    }
    $state = $this->submit($this->reload($node), new FormState(), 'Show what changes', ['mode' => TranslationModes::MODIFY]);
    $errors = implode(' ', array_map('strval', $state->getErrors()));
    $this->assertStringContainsString('First: ', $errors);
    $this->assertStringContainsString('Second: ', $errors);
  }

  /**
   * The switch of a published page needs the right to publish it.
   */
  public function testWorkflow(): void {
    $this->enableModules(['workflows', 'content_moderation']);
    $this->installEntitySchema('content_moderation_state');
    $this->installConfig(['content_moderation']);
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');
    $node = $this->createPage();
    foreach (['cs', 'de', 'at'] as $langcode) {
      $node->getTranslation($langcode)->set('moderation_state', 'published');
    }
    $node = $this->saveRevision($node);
    $values = ['mode' => TranslationModes::TAKE, 'source' => 'cs'];
    $drafter = $this->createUser([...self::EDITOR, 'use editorial transition create_new_draft'], 'drafter');
    $this->container->get('current_user')->setAccount($drafter);
    $state = $this->submit($node, new FormState(), 'Show what changes', $values);
    $this->assertNotSame([], $state->getErrors());

    $publisher = $this->createUser([...self::EDITOR, 'use editorial transition publish'], 'publisher');
    $this->container->get('current_user')->setAccount($publisher);
    $state = $this->submit($node, new FormState(), 'Show what changes', $values);
    $this->assertSame([], $state->getErrors());
    // The right can go before the second step.
    $this->container->get('current_user')->setAccount($drafter);
    $this->assertNotSame([], $this->submit($node, $state, 'Switch paragraphs', [])->getErrors());
    $this->assertSame($node->getRevisionId(), $this->reload($node)->getRevisionId());
    $this->container->get('current_user')->setAccount($publisher);
    $this->assertSame([], $this->submit($node, $state, 'Switch paragraphs', [])->getErrors());
    $this->assertSame(self::CS, $this->texts($this->reload($node), 'de'));
  }

  /**
   * The own list can grow in a translation, the shared one cannot.
   */
  public function testWidget(): void {
    EntityFormDisplay::create(['targetEntityType' => 'node', 'bundle' => 'page', 'mode' => 'default', 'status' => TRUE])
      ->setComponent(TranslationModes::SHARED, ['type' => 'paragraphs'])
      ->setComponent(TranslationModes::OWN, ['type' => 'drupal_kit_own_paragraphs'])
      ->save();
    foreach (['text', 'group'] as $type) {
      $this->container->get('entity_display.repository')->getFormDisplay('paragraph', $type)->save();
    }
    $creator = $this->createUser([...self::EDITOR, 'administer nodes', 'bypass node access'], 'creator');
    $this->container->get('current_user')->setAccount($creator);
    $node = $this->createPage();
    $node = $this->saveRevision($this->modes->change($node, 'de', TranslationModes::MODIFY)->node);
    $form = $this->container->get('entity.form_builder')->getForm($node->getTranslation('de'), 'default', ['langcode' => 'de']);
    $this->assertArrayHasKey('add_more', $form[TranslationModes::OWN]['widget']);
    $this->assertNotFalse($form[TranslationModes::OWN]['widget']['add_more']['#access'] ?? TRUE);
    $this->assertNotFalse($form[TranslationModes::OWN]['widget']['#access'] ?? TRUE);
    // Nobody adds paragraphs to a list that the language does not show.
    foreach (['cs', 'at'] as $langcode) {
      $other = $this->container->get('entity.form_builder')->getForm($node->getTranslation($langcode), 'default', ['langcode' => $langcode]);
      $this->assertFalse($other[TranslationModes::OWN]['widget']['#access'] ?? TRUE, $langcode);
    }
    foreach ([TranslationModes::OWN => TRUE, TranslationModes::SHARED => FALSE] as $name => $applicable) {
      $field = FieldConfig::loadByName('node', 'page', $name);
      $this->assertInstanceOf(FieldConfig::class, $field);
      $this->assertSame($applicable, OwnParagraphsWidget::isApplicable($field));
    }
    $this->assertEmpty(array_filter($form[TranslationModes::SHARED]['widget']['add_more'] ?? [], static fn ($child) => is_array($child) && isset($child['#type'])));
  }

  /**
   * Checks the access to the list, the switch of de and the switch of cs.
   *
   * @param list<bool> $expected
   *   The expected access to the three.
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user.
   */
  private function assertAccess(array $expected, NodeInterface $node, AccountInterface $account): void {
    $access = [Url::fromRoute('drupal_kit_paragraphs_i18n.overview', ['node' => $node->id()])->access($account)];
    foreach (['de', 'cs'] as $langcode) {
      $access[] = Url::fromRoute('drupal_kit_paragraphs_i18n.switch', ['node' => $node->id(), 'langcode' => $langcode])->access($account);
    }
    $this->assertSame($expected, $access);
  }

  /**
   * Denies the view of some languages, and of no other one.
   *
   * @param list<string> $langcodes
   *   The languages.
   */
  private function hide(array $langcodes): void {
    $this->container->get('state')->set('drupal_kit_paragraphs_i18n_test.hidden', $langcodes);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
  }

  /**
   * Renders the page of the list.
   */
  private function request(string $path): string {
    $route = $this->container->get('router')->match($path);
    $controller = $this->container->get('controller_resolver')->getControllerFromDefinition($route['_controller']);
    $this->assertIsCallable($controller);
    $build = $controller($route['node']);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Builds the second step of the form for de.
   *
   * A programmed form does not go on to the next step by itself.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function preview(NodeInterface $node, FormStateInterface $previous): array {
    $state = new FormState();
    $state->setStorage($previous->getStorage())->addBuildInfo('args', [$node, 'de']);
    return $this->container->get('form_builder')->buildForm(SwitchModeForm::class, $state);
  }

  /**
   * Presses a button of the form for de.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   * @param \Drupal\Core\Form\FormStateInterface $previous
   *   The state of the step before.
   * @param string $button
   *   The label of the button.
   * @param array<string, string> $values
   *   The values of the form.
   */
  private function submit(NodeInterface $node, FormStateInterface $previous, string $button, array $values): FormStateInterface {
    $state = new FormState();
    $state->setStorage($previous->getStorage());
    $state->setValues($values + ['op' => $button]);
    $state->addBuildInfo('args', [$node, 'de']);
    $state->setProgrammedBypassAccessCheck(FALSE);
    $this->container->get('form_builder')->submitForm(SwitchModeForm::class, $state);
    return $state;
  }

}
