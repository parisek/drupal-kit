<?php

declare(strict_types=1);

namespace Drupal\drupal_kit\EventSubscriber;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\Routing\CacheableRouteProviderInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\drupal_kit\Services\FeatureFlags;
use Drupal\drupal_kit\Services\FrontPage;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Makes the caches of a request follow the front page of its language.
 */
class FrontPageSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected FrontPage $frontPage,
    protected ConfigFactoryInterface $configFactory,
    protected RouteProviderInterface $routeProvider,
    protected CurrentPathStack $currentPath,
    protected PathMatcherInterface $pathMatcher,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // After the language of the request is known (255), before routing (32).
      KernelEvents::REQUEST => ['onRequest', 50],
      // Before the dynamic page cache stores the response (100).
      KernelEvents::RESPONSE => ['onResponse', 110],
      ConfigEvents::SAVE => 'onConfigChange',
      ConfigEvents::DELETE => 'onConfigChange',
    ];
  }

  /**
   * Puts the front page into the key of the route cache.
   *
   * The route provider stores which path `/` led to. FrontPage clears that
   * after a change of content. A change of access, such as a permission that a
   * visitor lost, clears nothing, and this key covers it.
   */
  public function onRequest(RequestEvent $event): void {
    if ($this->routeProvider instanceof CacheableRouteProviderInterface && $this->frontPage->isEnabled()) {
      $this->routeProvider->addExtraCacheKeyPart(
        'drupal_kit_front_page',
        $this->frontPage->path($this->frontPage->currentLangcode()) ?? '',
      );
    }
  }

  /**
   * Marks a response of a page that is the front page or can become it.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    if (!$response instanceof CacheableResponseInterface || !$this->frontPage->isEnabled()) {
      return;
    }
    // The path matcher alone is not enough: an error page and a redirect of the
    // front page have another route or none. The path alone is not either: the
    // setting of the site can hold an alias.
    $path = $this->currentPath->getPath($event->getRequest());
    if ($this->pathMatcher->isFrontPage() || $this->frontPage->isCandidate($path, $this->frontPage->currentLangcode())) {
      $response->addCacheableDependency((new CacheableMetadata())->addCacheTags([FrontPage::CACHE_TAG]));
    }
  }

  /**
   * Drops the cached pages when the flag or the settings change.
   *
   * A page that was cached while the feature was off does not have the tag.
   */
  public function onConfigChange(ConfigCrudEvent $event): void {
    $config = $event->getConfig();
    $flag = FeatureFlags::FLAG_FRONT_PAGE_PER_LANGUAGE;
    $changed = match ($config->getName()) {
      FrontPage::CONFIG_NAME,
      // The contexts of the type decide which config page a language reads.
      'config_pages.type.' . $this->configFactory->get(FrontPage::CONFIG_NAME)->get('config_page_type') => $this->frontPage->isEnabled(),
      // The object holds other flags too, and a flag that is declared as
      // FALSE changes nothing.
      FeatureFlags::CONFIG_NAME => (bool) $config->getOriginal($flag) !== (!$config->isNew() && $config->get($flag)),
      default => FALSE,
    };
    if ($changed) {
      $this->configFactory->reset('system.site');
      $this->cacheTagsInvalidator->invalidateTags(['rendered', 'http_response', 'route_match']);
    }
  }

}
