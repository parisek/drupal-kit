<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs_i18n_test\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeInterface;

/**
 * Denies the update and the view of the languages that the state names.
 */
final class LanguageAccessHooks {

  public function __construct(
    private readonly StateInterface $state,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_access() for nodes.
   */
  #[Hook('node_access')]
  public function nodeAccess(NodeInterface $node, string $operation): AccessResultInterface {
    $key = ['update' => 'denied', 'view' => 'hidden'][$operation] ?? NULL;
    $denied = $key === NULL ? [] : $this->state->get("drupal_kit_paragraphs_i18n_test.$key", []);
    return AccessResult::forbiddenIf(in_array($node->language()->getId(), $denied, TRUE))->setCacheMaxAge(0);
  }

}
