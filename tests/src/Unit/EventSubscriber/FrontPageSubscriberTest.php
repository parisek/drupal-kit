<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Unit\EventSubscriber;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\Routing\RouteProvider;
use Drupal\Tests\UnitTestCase;
use Drupal\drupal_kit\EventSubscriber\FrontPageSubscriber;
use Drupal\drupal_kit\Services\FrontPage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The key of the route cache holds the front page.
 *
 * A kernel test cannot show it: it swaps the route provider for one without a
 * cache.
 *
 * @group drupal_kit
 */
class FrontPageSubscriberTest extends UnitTestCase {

  /**
   * The key follows the picked page, and with the flag off there is none.
   */
  public function testKeyOfTheRouteCache(): void {
    foreach ([[FALSE, NULL, []], [TRUE, '/node/5', ['/node/5']], [TRUE, NULL, ['']]] as [$enabled, $path, $expected]) {
      $front_page = $this->createStub(FrontPage::class);
      $front_page->method('isEnabled')->willReturn($enabled);
      $front_page->method('path')->willReturn($path);
      $front_page->method('currentLangcode')->willReturn('cs');
      $keys = [];
      $provider = $this->createStub(RouteProvider::class);
      $provider->method('addExtraCacheKeyPart')->willReturnCallback(function (string $name, string $value) use (&$keys): void {
        $keys[] = $value;
      });
      $subscriber = new FrontPageSubscriber(
        $front_page,
        $this->createStub(ConfigFactoryInterface::class),
        $provider,
        $this->createStub(CurrentPathStack::class),
        $this->createStub(PathMatcherInterface::class),
        $this->createStub(CacheTagsInvalidatorInterface::class),
      );
      $kernel = $this->createStub(HttpKernelInterface::class);
      $subscriber->onRequest(new RequestEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST));
      $this->assertSame($expected, $keys);
    }
  }

}
