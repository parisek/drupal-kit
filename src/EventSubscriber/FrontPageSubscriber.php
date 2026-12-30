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
      $this->routeProvider->addExtraCacheKeyPart('drupal_kit_front_page', $this->path());
    }
  }

  /**
   * Marks a response that depends on which page is the front page.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    if (!$response instanceof CacheableResponseInterface || !$this->frontPage->isEnabled()) {
      return;
    }
    // The path, and not PathMatcher::isFrontPage(): an error page and a
    // redirect of the front page have another route or none.
    if ($this->currentPath->getPath($event->getRequest()) === $this->path()) {
      $response->addCacheableDependency((new CacheableMetadata())->addCacheTags([FrontPage::CACHE_TAG]));
    }
  }

  /**
   * Drops the cached pages when the flag or the settings change.
   *
   * A page that was cached while the feature was off does not have the tag.
   */
  public function onConfigChange(ConfigCrudEvent $event): void {
    if (in_array($event->getConfig()->getName(), [FeatureFlags::CONFIG_NAME, FrontPage::CONFIG_NAME], TRUE)) {
      $this->configFactory->reset('system.site');
      $this->cacheTagsInvalidator->invalidateTags(['rendered', 'http_response', 'route_match']);
    }
  }

  /**
   * The path of the front page, without a query string.
   */
  protected function path(): string {
    $front = (string) $this->configFactory->get('system.site')->get('page.front');
    return strtok($front, '?#') ?: '';
  }

}
