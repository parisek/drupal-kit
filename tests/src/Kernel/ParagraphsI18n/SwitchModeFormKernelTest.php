<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\ParagraphsI18n;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\drupal_kit_paragraphs_i18n\Form\SwitchModeForm;
use Drupal\drupal_kit_paragraphs_i18n\TranslationModes;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The admin pages of the switch, and the widget of the own list.
 */
#[Group('drupal_kit')]
#[RunTestsInSeparateProcesses]
final class SwitchModeFormKernelTest extends ParagraphsI18nKernelTestBase {

  private const EDITOR = ['access content', 'edit any page content', 'switch paragraph translation mode'];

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
   * Only an editor of the page with the permission gets the pages.
   */
  public function testAccess(): void {
    $node = $this->createPage();
    $this->assertAccess([TRUE, TRUE, FALSE], $node, $this->editor);
    foreach ([array_slice(self::EDITOR, 0, 2), [self::EDITOR[0], self::EDITOR[2]]] as $index => $permissions) {
      $account = $this->createUser($permissions, 'other' . $index);
      $this->assertAccess([FALSE, FALSE, FALSE], $node, $account);
    }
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
    // A programmed form does not go on to the next step by itself.
    $next = new FormState();
    $next->setStorage($state->getStorage())->addBuildInfo('args', [$node, 'de']);
    $form = $this->container->get('form_builder')->buildForm(SwitchModeForm::class, $next);
    $this->assertCount(2, $form['copied']['#items']);
    $this->assertStringContainsString('Einleitung', $form['copied']['#items'][0]);
    $this->assertSame($node->getRevisionId(), $this->reload($node)->getRevisionId());

    $state = $this->submit($node, $state, 'Switch', []);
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
   * A change between the two steps stops the switch.
   */
  public function testChangeBetweenTheSteps(): void {
    $node = $this->createPage();
    $state = $this->submit($node, new FormState(), 'Show what changes', ['mode' => TranslationModes::MODIFY]);
    $changed = $this->saveRevision($node->setTitle('Jiná'));
    $state = $this->submit($changed, $state, 'Switch', []);
    $this->assertNotSame([], $state->getErrors());
    $this->assertSame(TranslationModes::SHARE, $this->modes->mode($this->reload($node)->getTranslation('de')));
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
