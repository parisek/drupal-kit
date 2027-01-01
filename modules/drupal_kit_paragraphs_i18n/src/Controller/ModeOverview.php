<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs_i18n\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\drupal_kit_paragraphs_i18n\TranslationModes;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists the languages of a page with the paragraphs that each one shows.
 */
final class ModeOverview extends ControllerBase {

  public function __construct(
    private readonly TranslationModes $modes,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get(TranslationModes::class));
  }

  /**
   * Allows the page where a language can leave the shared paragraphs.
   *
   * A user can have the right to edit only some of the languages.
   */
  public function access(NodeInterface $node, AccountInterface $account): AccessResultInterface {
    $languages = array_keys($node->getTranslationLanguages());
    $update = AccessResult::neutral();
    foreach ($languages as $langcode) {
      $one = $node->getTranslation($langcode)->access('update', $account, TRUE);
      $update = AccessResult::allowedIf($update->isAllowed() || $one->isAllowed())
        ->addCacheableDependency($update)
        ->addCacheableDependency($one);
    }
    return AccessResult::allowedIf($this->modes->supports($node) && count($languages) > 1)
      ->addCacheableDependency($node)
      ->andIf($update);
  }

  /**
   * Builds the list.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function build(NodeInterface $node): array {
    $rows = [];
    foreach ($node->getTranslationLanguages() as $langcode => $language) {
      $translation = $node->getTranslation($langcode);
      $link = Url::fromRoute('drupal_kit_paragraphs_i18n.switch', ['node' => $node->id(), 'langcode' => $langcode]);
      $default = $translation->isDefaultTranslation();
      $rows[$langcode] = [
        $language->getName(),
        $default
          ? $this->t('Shared paragraphs (default language)')
          : $this->hiddenLabel($translation) ?? self::label($this->modes->mode($translation), $this->modes->source($translation)),
        count($this->modes->shown($translation)),
        [
          'data' => [
            '#type' => 'link',
            '#title' => $this->t('Switch paragraphs'),
            '#url' => $link,
            '#access' => $link->access(),
          ],
        ],
      ];
    }
    return [
      '#type' => 'table',
      '#header' => [
        $this->t('Language'),
        $this->t('What it shows'),
        $this->t('Number of paragraphs'),
        $this->t('Operations'),
      ],
      '#rows' => $rows,
      '#cache' => ['tags' => $node->getCacheTags(), 'contexts' => ['user']],
    ];
  }

  /**
   * Says why a language does not show the source that it names, if so.
   */
  private function hiddenLabel(NodeInterface $translation): ?TranslatableMarkup {
    $source = $this->modes->hiddenSource($translation);
    return $source === NULL ? NULL : $this->t('Shared paragraphs, because the language @langcode is not published', ['@langcode' => $source]);
  }

  /**
   * Names a mode in the words of an editor.
   */
  public static function label(string $mode, ?string $source = NULL): TranslatableMarkup {
    return match (TRUE) {
      $mode === TranslationModes::MODIFY => new TranslatableMarkup('Own paragraphs'),
      $mode === TranslationModes::TAKE && $source !== NULL => new TranslatableMarkup('Paragraphs of the language @langcode', ['@langcode' => $source]),
      $mode === TranslationModes::TAKE => new TranslatableMarkup('Paragraphs of another language'),
      default => new TranslatableMarkup('Shared paragraphs'),
    };
  }

}
