<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs_i18n\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\drupal_kit_paragraphs_i18n\Controller\ModeOverview;
use Drupal\drupal_kit_paragraphs_i18n\ModeChange;
use Drupal\drupal_kit_paragraphs_i18n\ModeException;
use Drupal\drupal_kit_paragraphs_i18n\TranslationModes;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Switches the paragraphs of one language, after a preview.
 */
final class SwitchModeForm extends FormBase {

  public function __construct(
    protected TranslationModes $modes,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(TranslationModes::class),
      $container->get('entity_type.manager'),
      $container->get('datetime.time'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'drupal_kit_paragraphs_i18n_switch';
  }

  /**
   * Allows the switch of a language that the user may edit.
   */
  public function access(NodeInterface $node, string $langcode, AccountInterface $account): AccessResultInterface {
    if (!$this->modes->supports($node) || !$node->hasTranslation($langcode) || $node->getTranslation($langcode)->isDefaultTranslation()) {
      return AccessResult::forbidden()->addCacheableDependency($node);
    }
    return AccessResult::allowed()
      ->andIf($node->getTranslation($langcode)->access('update', $account, TRUE))
      ->addCacheableDependency($node);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   * @param \Drupal\node\NodeInterface|null $node
   *   The page.
   * @param string $langcode
   *   The language to switch.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL, string $langcode = ''): array {
    assert($node !== NULL);
    $form_state->set('node', $node->id());
    $form_state->set('langcode', $langcode);
    $preview = $form_state->get('preview');
    if ($preview !== NULL) {
      return $this->buildPreview($form, $form_state, $node, $langcode, $preview);
    }

    $translation = $node->getTranslation($langcode);
    $options = [];
    foreach ($this->modes->modes($node) as $mode) {
      $options[$mode] = ModeOverview::label($mode);
    }
    $languages = [];
    foreach ($node->getTranslationLanguages() as $code => $language) {
      if ($code !== $langcode) {
        $languages[$code] = $language->getName();
      }
    }
    $hidden = $this->modes->hiddenSource($translation);
    if ($hidden !== NULL) {
      $form['hidden_source'] = [
        '#type' => 'item',
        '#markup' => $this->t('This language takes its paragraphs from the language %langcode, which is not published. Until it is, the shared paragraphs show.', ['%langcode' => $hidden]),
      ];
    }
    $form['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('What the language @language shows', ['@language' => $translation->language()->getName()]),
      '#options' => $options,
      '#default_value' => $form_state->getValue('mode') ?? $this->modes->mode($translation),
      '#required' => TRUE,
    ];
    $form['source'] = [
      '#type' => 'select',
      '#title' => $this->t('Take the paragraphs from'),
      '#options' => $languages,
      '#default_value' => $form_state->getValue('source') ?? $this->modes->source($translation) ?? $hidden,
      '#access' => isset($options[TranslationModes::TAKE]),
      '#states' => ['visible' => [':input[name="mode"]' => ['value' => TranslationModes::TAKE]]],
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['preview'] = [
      '#type' => 'submit',
      '#value' => $this->t('Show what changes'),
      '#submit' => ['::submitPreview'],
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * Builds the second step: what changes, and the button that saves it.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   * @param string $langcode
   *   The language to switch.
   * @param array{mode: string, source: string|null, state: string} $preview
   *   The choice of the first step.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function buildPreview(array $form, FormStateInterface $form_state, NodeInterface $node, string $langcode, array $preview): array {
    $form['actions'] = ['#type' => 'actions', '#weight' => 100];
    $form['actions']['back'] = [
      '#type' => 'submit',
      '#value' => $this->t('Back'),
      '#submit' => ['::submitBack'],
      '#weight' => 10,
      '#limit_validation_errors' => [],
    ];
    try {
      $change = $this->modes->change($node, $langcode, $preview['mode'], $preview['source']);
    }
    catch (ModeException $e) {
      // Someone changed the page since the first step, which checked this.
      $form['refused'] = ['#markup' => $e->text];
      return $form;
    }
    $refusal = $this->refuseHidden($node, $langcode, $preview['mode'], $preview['source']);
    if ($refusal !== NULL) {
      $form['refused'] = ['#markup' => $refusal];
      return $form;
    }
    $form['summary'] = [
      '#type' => 'item',
      '#title' => $this->t('What changes'),
      '#markup' => $this->t('@language: @from → @to', [
        '@language' => $node->getTranslation($langcode)->language()->getName(),
        '@from' => ModeOverview::label($change->from, $this->modes->source($node->getTranslation($langcode))),
        '@to' => ModeOverview::label($change->to, $change->source),
      ]),
    ];
    $lists = [
      'copied' => $this->t('Copied into the own paragraphs of the language'),
      'dropped' => $this->t('No longer shown; they stay in the revisions of the page'),
      'untranslated' => $this->t('Without a translation: the text of the default language shows, or nothing'),
    ];
    foreach ($lists as $name => $title) {
      $paragraphs = $this->paragraphs($change, $name);
      if ($paragraphs !== []) {
        $form[$name] = [
          '#theme' => 'item_list',
          '#title' => $title,
          '#items' => array_map($this->describe(...), $paragraphs),
        ];
      }
    }
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Switch paragraphs'),
      '#button_type' => 'primary',
      '#validate' => ['::validateSwitch'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->get('preview') !== NULL) {
      return;
    }
    $mode = (string) $form_state->getValue('mode');
    $source = $mode === TranslationModes::TAKE ? (string) $form_state->getValue('source') : NULL;
    $node = $this->load($form_state);
    try {
      $change = $this->modes->change($node, (string) $form_state->get('langcode'), $mode, $source);
    }
    catch (ModeException $e) {
      $form_state->setErrorByName($e->reason === ModeException::WRONG_SOURCE ? 'source' : 'mode', $e->text);
      return;
    }
    $refusal = $this->refuseHidden($node, (string) $form_state->get('langcode'), $mode, $source);
    if ($refusal !== NULL) {
      $form_state->setErrorByName($source === NULL ? 'mode' : 'source', $refusal);
      return;
    }
    if (!$change->changed) {
      $form_state->setErrorByName('mode', $this->t('The language already shows this. Choose something else.'));
      return;
    }
    if (!$this->validateChange($change, $form_state)) {
      return;
    }
    $form_state->setTemporaryValue('choice', [
      'mode' => $mode,
      'source' => $source,
      'state' => self::stateOf($node, $change),
    ]);
  }

  /**
   * Goes to the preview.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   */
  public function submitPreview(array &$form, FormStateInterface $form_state): void {
    $form_state->set('preview', $form_state->getTemporaryValue('choice'));
    $form_state->setRebuild();
  }

  /**
   * Goes back to the choice.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   */
  public function submitBack(array &$form, FormStateInterface $form_state): void {
    $form_state->set('preview', NULL);
    $form_state->setRebuild();
  }

  /**
   * Prepares the switch again, on the page as it is now.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   */
  public function validateSwitch(array &$form, FormStateInterface $form_state): void {
    $preview = $form_state->get('preview');
    $node = $this->load($form_state);
    try {
      $change = $this->modes->change($node, (string) $form_state->get('langcode'), $preview['mode'], $preview['source']);
    }
    catch (ModeException $e) {
      $form_state->setErrorByName('', $e->text);
      return;
    }
    $refusal = $this->refuseHidden($node, (string) $form_state->get('langcode'), $preview['mode'], $preview['source']);
    if ($refusal !== NULL) {
      $form_state->setErrorByName('', $refusal);
      return;
    }
    if (self::stateOf($node, $change) !== $preview['state']) {
      $form_state->setErrorByName('', $this->t('Someone changed the page in the meantime. Go back and look at the changes again.'));
      return;
    }
    if ($this->validateChange($change, $form_state)) {
      $form_state->setTemporaryValue('change', $change);
    }
  }

  /**
   * Refuses paragraphs of a language that the user may not view.
   *
   * To take them shows them to everyone who reads the page, and a copy of what
   * another language shows does too.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page before the switch.
   * @param string $langcode
   *   The language to switch.
   * @param string $mode
   *   The mode to switch to.
   * @param string|null $source
   *   The language to take the paragraphs from.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   Why not, or NULL.
   */
  private function refuseHidden(NodeInterface $node, string $langcode, string $mode, ?string $source): ?TranslatableMarkup {
    if ($mode === TranslationModes::MODIFY) {
      $source = $this->modes->source($node->getTranslation($langcode));
    }
    if ($source === NULL || $node->getTranslation($source)->access('view', $this->currentUser())) {
      return NULL;
    }
    return $this->t('You may not view this page in the language %langcode, so you cannot use its paragraphs.', ['%langcode' => $source]);
  }

  /**
   * Refuses a switch that the page does not accept.
   *
   * A workflow gives its answer here: the switch keeps the state of the page,
   * and the user needs a transition that does so. Without the check a user
   * who may only make drafts would change a published page.
   */
  private function validateChange(ModeChange $change, FormStateInterface $form_state): bool {
    $node = $change->node->getTranslation($change->langcode);
    $messages = [];
    foreach ($node->validate() as $violation) {
      $name = explode('.', $violation->getPropertyPath())[0];
      $label = $node->hasField($name) ? $node->getFieldDefinition($name)?->getLabel() . ': ' : '';
      $messages[] = $label . PlainTextOutput::renderFromHtml($violation->getMessage());
    }
    if ($messages !== []) {
      // A form keeps one error per element.
      $form_state->setErrorByName('', implode(' ', $messages));
    }
    return $messages === [];
  }

  /**
   * Identifies the state of the page that a preview shows.
   *
   * The revision is not enough, because a save can keep it.
   */
  private static function stateOf(NodeInterface $node, ModeChange $change): string {
    $ids = static fn (array $paragraphs): array => array_map(static fn (ParagraphInterface $paragraph) => $paragraph->getRevisionId(), $paragraphs);
    return Json::encode([
      $node->getRevisionId(),
      $node->getChangedTimeAcrossTranslations(),
      $ids($change->copied),
      $ids($change->dropped),
      $ids($change->untranslated),
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $change = $form_state->getTemporaryValue('change');
    assert($change instanceof ModeChange);
    $node = $change->node->getTranslation($change->langcode);
    $node->setNewRevision(TRUE);
    $node->setRevisionUserId((int) $this->currentUser()->id());
    $node->setRevisionCreationTime($this->time->getRequestTime());
    $node->setRevisionLogMessage((string) $this->t('Paragraphs of the language @langcode: @mode', [
      '@langcode' => $change->langcode,
      '@mode' => ModeOverview::label($change->to, $change->source),
    ]));
    $node->save();
    $this->messenger()->addStatus($this->t('The paragraphs of the language were switched.'));
    $form_state->setRedirect('drupal_kit_paragraphs_i18n.overview', ['node' => $node->id()]);
  }

  /**
   * Loads the page as it is stored now.
   */
  private function load(FormStateInterface $form_state): NodeInterface {
    $node = $this->entityTypeManager->getStorage('node')->loadUnchanged($form_state->get('node'));
    assert($node instanceof NodeInterface);
    return $node;
  }

  /**
   * Returns one of the lists of a change.
   *
   * @return list<\Drupal\paragraphs\ParagraphInterface>
   *   The paragraphs.
   */
  private function paragraphs(ModeChange $change, string $name): array {
    return match ($name) {
      'copied' => $change->copied,
      'dropped' => $change->dropped,
      default => $change->untranslated,
    };
  }

  /**
   * Names a paragraph: its type and, for who may view it, its start.
   */
  private function describe(ParagraphInterface $paragraph): string {
    $type = $paragraph->getParagraphType()?->label() ?? $paragraph->bundle();
    if (!$paragraph->access('view', $this->currentUser())) {
      return (string) $type;
    }
    $summary = trim(strip_tags((string) $paragraph->getSummary(['show_behavior_summary' => FALSE])));
    return $summary === '' ? (string) $type : $type . ': ' . $summary;
  }

}
