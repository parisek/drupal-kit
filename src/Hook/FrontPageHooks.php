<?php

declare(strict_types=1);

namespace Drupal\drupal_kit\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\drupal_kit\Services\FrontPage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps the cached front page right after a change of content.
 */
class FrontPageHooks {

  public function __construct(
    #[Autowire(service: 'drupal_kit.front_page')]
    protected FrontPage $frontPage,
  ) {}

  /**
   * Implements hook_entity_insert() and hook_entity_update().
   */
  #[Hook('entity_insert')]
  #[Hook('entity_update')]
  public function entitySaved(EntityInterface $entity): void {
    $this->frontPage->entityChanged($entity);
  }

  /**
   * Implements hook_entity_delete().
   */
  #[Hook('entity_delete')]
  public function entityDeleted(EntityInterface $entity): void {
    $this->frontPage->entityChanged($entity, TRUE);
  }

}
