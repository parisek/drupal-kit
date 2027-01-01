<?php

declare(strict_types=1);

namespace Drupal\drupal_kit\Services;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ConfigFactoryOverrideInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Utility\Error;
use Drupal\config_pages\ConfigPagesTypeInterface;
use Drupal\language\Config\LanguageConfigFactoryOverrideInterface;

/**
 * Takes the front page of each language from a field of a config page.
 *
 * An editor picks the page in a reference field, instead of a site owner in
 * the translation of `system.site`. Everything in Drupal that asks for the
 * front page (routing, "is front page", breadcrumb, redirect to `/`) reads
 * `system.site:page.front`, so this service overrides that one value for the
 * reader. The stored config does not change, and a config export neither.
 *
 * It acts only behind FeatureFlags::FLAG_FRONT_PAGE_PER_LANGUAGE, and only for
 * a page that an anonymous visitor can open in that language. In every other
 * case the value of the site stays: a front page that answers 403 or 404 is
 * worse than an old one.
 */
class FrontPage implements ConfigFactoryOverrideInterface {

  /**
   * The settings: which config page type and which field name the page.
   */
  public const CONFIG_NAME = 'drupal_kit.front_page';

  /**
   * The cache tag of every response that was the front page.
   */
  public const CACHE_TAG = 'drupal_kit_front_page';

  /**
   * The context of config_pages that gives a type one page per language.
   */
  protected const LANGUAGE_CONTEXT = 'language';

  /**
   * Whether a lookup runs.
   *
   * An access check may itself read system.site, which asks this service.
   */
  protected bool $resolving = FALSE;

  /**
   * Whether something read system.site during the lookup.
   */
  protected bool $readWhileResolving = FALSE;

  /**
   * Constructs the service.
   *
   * @param \Closure $configFactory
   *   Returns the config factory. It is a closure because the config factory
   *   needs this service first.
   * @param \Closure $featureFlags
   *   Returns the flags, which need the config factory.
   * @param \Closure $entityTypeManager
   *   Returns the entity type manager, which needs the config factory.
   * @param \Closure $cacheTagsInvalidator
   *   Returns the cache tags invalidator, which collects every cache bin.
   * @param \Closure $logger
   *   Returns the logger factory.
   * @param \Drupal\Core\Language\LanguageDefault $languageDefault
   *   The default language of the site.
   * @param \Drupal\language\Config\LanguageConfigFactoryOverrideInterface|null $languageOverride
   *   Knows the language config is read in; NULL without the language module.
   */
  public function __construct(
    protected \Closure $configFactory,
    protected \Closure $featureFlags,
    protected \Closure $entityTypeManager,
    protected \Closure $cacheTagsInvalidator,
    protected \Closure $logger,
    protected LanguageDefault $languageDefault,
    protected ?LanguageConfigFactoryOverrideInterface $languageOverride = NULL,
  ) {}

  /**
   * Whether the site turned the feature on.
   */
  public function isEnabled(): bool {
    return $this->flags()->enabled(FeatureFlags::FLAG_FRONT_PAGE_PER_LANGUAGE);
  }

  /**
   * The internal path of the front page that an editor picked for a language.
   *
   * @param string $langcode
   *   The language.
   *
   * @return string|null
   *   A path such as `/node/5`, or NULL when the setting of the site applies:
   *   the feature is off, the field is empty, or an anonymous visitor cannot
   *   open the page in that language.
   */
  public function path(string $langcode): ?string {
    if ($this->resolving) {
      return NULL;
    }
    $this->resolving = TRUE;
    try {
      $page = $this->isEnabled() ? $this->target($langcode) : NULL;
      if ($page === NULL || !$page->hasTranslation($langcode) || !$page->hasLinkTemplate('canonical')) {
        return NULL;
      }
      $page = $page->getTranslation($langcode);
      if ($page instanceof EntityPublishedInterface && !$page->isPublished()) {
        return NULL;
      }
      if (!$page->access('view', new AnonymousUserSession())) {
        return NULL;
      }
      return '/' . $page->toUrl('canonical')->getInternalPath();
    }
    catch (\Throwable $e) {
      // Every page reads system.site, so a failure here, such as a table that
      // an update still has to make, must not take the site down.
      Error::logException(($this->logger)()->get('drupal_kit'), $e);
      return NULL;
    }
    finally {
      $this->resolving = FALSE;
      if ($this->readWhileResolving) {
        // That read got the setting of the site, and the config factory would
        // give the same object to everyone for the rest of the request.
        $this->readWhileResolving = FALSE;
        $this->configFactory()->reset('system.site');
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param list<string> $names
   *   The names of the config objects.
   *
   * @return array<string, array<string, mixed>>
   *   The overrides, keyed by name.
   */
  public function loadOverrides($names): array {
    if (!in_array('system.site', $names, TRUE)) {
      return [];
    }
    if ($this->resolving) {
      $this->readWhileResolving = TRUE;
      return [];
    }
    $path = $this->path($this->currentLangcode());
    return $path === NULL ? [] : ['system.site' => ['page' => ['front' => $path]]];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheSuffix(): string {
    // The language is in the suffix of the language override already.
    return 'DrupalKitFrontPage';
  }

  /**
   * {@inheritdoc}
   */
  public function createConfigObject($name, $collection = StorageInterface::DEFAULT_COLLECTION) {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata($name): CacheableMetadata {
    $metadata = new CacheableMetadata();
    if ($name === 'system.site' && !$this->resolving && $this->isEnabled()) {
      // No cache tag here: nearly every page prints the site name, and a new
      // front page would clear them all. FrontPageSubscriber tags the pages
      // that can be the front page.
      if ($this->languageOverride !== NULL) {
        $metadata->addCacheContexts(['languages:language_interface']);
      }
    }
    return $metadata;
  }

  /**
   * Whether a path is the front page of a language, or can become it.
   *
   * The page in the setting of the site takes over when the picked page goes,
   * and nothing about that page itself changes then. So its own address needs
   * the tag before that.
   *
   * @param string $path
   *   An internal path.
   * @param string $langcode
   *   The language.
   */
  public function isCandidate(string $path, string $langcode): bool {
    $site = $this->languageOverride?->getOverride($langcode, 'system.site')->get('page.front')
      ?? $this->configFactory()->getEditable('system.site')->get('page.front');
    foreach ([$this->path($langcode), $site] as $front) {
      if (is_string($front) && strtok($front, '?#') === $path) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Drops what is cached about the front page after a change of content.
   *
   * Two changes matter: the config page names another page, or the page that
   * it names was published, unpublished, translated or deleted. Another save
   * of that page clears its own cache tag, and that is enough. A draft
   * changes nothing that visitors see.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity that was saved or deleted.
   * @param bool $deleted
   *   Whether it was deleted.
   */
  public function entityChanged(EntityInterface $entity, bool $deleted = FALSE): void {
    if (!$entity instanceof ContentEntityInterface || !$this->isEnabled()) {
      return;
    }
    $original = $deleted ? NULL : $entity->getOriginal();
    $original = $original instanceof ContentEntityInterface ? $original : NULL;
    $tags = [];
    if ($entity->getEntityTypeId() === 'config_pages') {
      if ($entity->bundle() !== $this->setting('config_page_type')) {
        return;
      }
      $after = $this->referenced($entity);
      $before = $original === NULL ? NULL : $this->referenced($original);
      // The same config page can hold other settings, such as the footer. A
      // save of those changes nothing here.
      if ($original !== NULL && $before?->id() === $after?->id()) {
        return;
      }
      $tags = [...$before?->getCacheTags() ?? [], ...$after?->getCacheTags() ?? []];
    }
    elseif (!$entity->isDefaultRevision() && !$deleted) {
      return;
    }
    // The original is the revision that was loaded. When that is a draft, it
    // does not tell what visitors saw before.
    elseif ($original?->isDefaultRevision() && self::published($original) === self::published($entity)) {
      return;
    }
    elseif (!$this->isTarget($entity)) {
      return;
    }
    $this->configFactory()->reset('system.site');
    // The route provider keeps the path that `/` led to under route_match.
    ($this->cacheTagsInvalidator)()->invalidateTags(array_unique([self::CACHE_TAG, 'route_match', ...$tags]));
  }

  /**
   * The languages in which an entity is published.
   *
   * @return list<string>
   *   The language codes, sorted.
   */
  protected static function published(ContentEntityInterface $entity): array {
    $langcodes = array_filter(
      array_map('strval', array_keys($entity->getTranslationLanguages())),
      function (string $langcode) use ($entity): bool {
        $translation = $entity->getTranslation($langcode);
        return !$translation instanceof EntityPublishedInterface || $translation->isPublished();
      },
    );
    sort($langcodes);
    return $langcodes;
  }

  /**
   * Whether the config page of any language names this entity.
   */
  protected function isTarget(ContentEntityInterface $entity): bool {
    $type = $this->setting('config_page_type');
    if ($type === '' || !$entity->hasLinkTemplate('canonical')) {
      return FALSE;
    }
    foreach ($this->entityTypeManager()->getStorage('config_pages')->loadByProperties(['type' => $type]) as $page) {
      $items = $page instanceof ContentEntityInterface ? $this->references($page) : NULL;
      if ($items === NULL || $items->getFieldDefinition()->getSetting('target_type') !== $entity->getEntityTypeId()) {
        continue;
      }
      if (in_array((string) $entity->id(), array_map('strval', array_column($items->getValue(), 'target_id')), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The page that the config page of a language names.
   */
  protected function target(string $langcode): ?ContentEntityInterface {
    $type_id = $this->setting('config_page_type');
    $type = $type_id === '' ? NULL : $this->entityTypeManager()->getStorage('config_pages_type')->load($type_id);
    if (!$type instanceof ConfigPagesTypeInterface) {
      return NULL;
    }
    $contexts = array_keys(array_filter($type->get('context')['group'] ?? []));
    // Another context, for example of a domain, has no value for a language
    // alone. Such a type is not supported.
    if (array_diff($contexts, [self::LANGUAGE_CONTEXT]) !== []) {
      return NULL;
    }
    // The key that config_pages stores. ConfigPagesType::getContextData()
    // gives it only for the language of the current request.
    $context = $contexts === [] ? [] : [[self::LANGUAGE_CONTEXT => $langcode]];
    $pages = $this->entityTypeManager()->getStorage('config_pages')->loadByProperties([
      'type' => $type_id,
      'context' => serialize($context),
    ]);
    $page = reset($pages);
    return $page instanceof ContentEntityInterface ? $this->referenced($page) : NULL;
  }

  /**
   * The first entity in the field of a config page.
   */
  protected function referenced(ContentEntityInterface $page): ?ContentEntityInterface {
    $target = $this->references($page)?->referencedEntities()[0] ?? NULL;
    return $target instanceof ContentEntityInterface ? $target : NULL;
  }

  /**
   * The items of the field, or NULL when it is no reference field.
   *
   * @return \Drupal\Core\Field\EntityReferenceFieldItemListInterface<\Drupal\Core\Entity\EntityInterface>|null
   *   The items.
   */
  protected function references(ContentEntityInterface $page): ?EntityReferenceFieldItemListInterface {
    $field = $this->setting('field');
    $items = $field !== '' && $page->hasField($field) ? $page->get($field) : NULL;
    return $items instanceof EntityReferenceFieldItemListInterface ? $items : NULL;
  }

  /**
   * The language in which Drupal reads config now.
   */
  public function currentLangcode(): string {
    return ($this->languageOverride?->getLanguage() ?? $this->languageDefault->get())->getId();
  }

  /**
   * One setting of drupal_kit.front_page, '' when it is missing.
   */
  protected function setting(string $name): string {
    $value = $this->configFactory()->get(self::CONFIG_NAME)->get($name);
    return is_string($value) ? $value : '';
  }

  /**
   * The config factory.
   */
  protected function configFactory(): ConfigFactoryInterface {
    return ($this->configFactory)();
  }

  /**
   * The feature flags.
   */
  protected function flags(): FeatureFlags {
    return ($this->featureFlags)();
  }

  /**
   * The entity type manager.
   */
  protected function entityTypeManager(): EntityTypeManagerInterface {
    return ($this->entityTypeManager)();
  }

}
