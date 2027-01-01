<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\FrontPage;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Link;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\config_pages\Entity\ConfigPages;
use Drupal\config_pages\Entity\ConfigPagesType;
use Drupal\drupal_kit\Services\FrontPage;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorageInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The front page of each language comes from a field of a config page.
 *
 * The requests go through the whole kernel with the page cache on, because
 * the caches are where an old front page would stay.
 *
 * @group drupal_kit
 */
class FrontPageKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'config_pages',
    'content_translation',
    'drupal_kit',
    'dynamic_page_cache',
    'field',
    'filter',
    'language',
    'node',
    'page_cache',
    'path_alias',
    'system',
    'text',
    'user',
  ];

  /**
   * The pages: the front page of the site, and two an editor can pick.
   *
   * @var array<string, \Drupal\node\NodeInterface>
   */
  protected array $pages = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Core caches no page for a request on the command line.
    foreach (['page_cache_request_policy', 'dynamic_page_cache_request_policy'] as $id) {
      $container->register($id, RequestPolicyInterface::class)
        ->setFactory([static::class, 'cachePolicy'])
        ->setArguments([$id === 'page_cache_request_policy', new Reference('current_user')])
        ->setPublic(TRUE);
    }
    // The base class puts in a route provider without a cache, and the route
    // cache is one of those that keep an old front page.
    $id = 'router.route_provider';
    while ($container->hasAlias($id)) {
      $id = (string) $container->getAlias($id);
    }
    $container->setDefinition($id, $container->getDefinition('test.router.route_provider'));
  }

  /**
   * A policy that lets the requests of the test into the page caches.
   *
   * @param bool $anonymous_only
   *   Whether the cache is only for visitors.
   * @param \Drupal\Core\Session\AccountInterface $user
   *   The user of the request.
   */
  public static function cachePolicy(bool $anonymous_only, AccountInterface $user): RequestPolicyInterface {
    return new class($anonymous_only, $user) implements RequestPolicyInterface {

      public function __construct(
        private readonly bool $anonymousOnly,
        private readonly AccountInterface $user,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function check(Request $request): string {
        return $this->anonymousOnly && $this->user->isAuthenticated() ? self::DENY : self::ALLOW;
      }

    };
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('config_pages');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'language', 'filter', 'node', 'user', 'drupal_kit']);
    $this->config('system.performance')->set('cache.page.max_age', 3600)->save();
    ConfigurableLanguage::createFromLangcode('cs')->save();
    $this->config('language.negotiation')->set('url.prefixes', ['en' => '', 'cs' => 'cs'])->save();
    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID] as $id) {
      Role::load($id)?->grantPermission('access content')->save();
    }
    // User 1 passes every access check, so it must not be the test user.
    $this->createUser();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    foreach (['site', 'first', 'second'] as $name) {
      $node = Node::create(['type' => 'page', 'title' => "$name en", 'langcode' => 'en', 'status' => 1]);
      $node->addTranslation('cs', ['title' => "$name cs", 'status' => 1]);
      $node->save();
      $this->pages[$name] = $node;
    }
    $this->config('system.site')->set('page.front', '/node/' . $this->pages['site']->id())->save();
    $this->addConfigPageType(['language' => TRUE]);
    $this->container->get('kernel')->rebuildContainer();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Implements hook_page_attachments().
   *
   * Tells in headers what the page itself knew, so a copy from the page cache
   * tells it too.
   *
   * @param array<string, mixed> $attachments
   *   The attachments of the page.
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $links = \Drupal::service('breadcrumb')->build(\Drupal::routeMatch())->getLinks();
    $trail = array_map(fn (Link $link): string => $link->getUrl()->toString(), $links);
    $front = \Drupal::service('path.matcher')->isFrontPage() ? 'yes' : 'no';
    $attachments['#attached']['http_header'][] = ['X-Front', $front];
    $attachments['#attached']['http_header'][] = ['X-Breadcrumb', implode(' ', $trail)];
    $attachments['#cache']['contexts'][] = 'url.path';
  }

  /**
   * Implements hook_ENTITY_TYPE_access() for nodes.
   *
   * Reads the config that the front page overrides, as an access module may.
   */
  #[Hook('node_access')]
  public function nodeAccess(): AccessResultInterface {
    if (\Drupal::state()->get('front_page_test.read_site')) {
      \Drupal::config('system.site')->get('name');
    }
    return AccessResult::neutral();
  }

  /**
   * With the flag off, as it ships, the field changes nothing.
   */
  public function testOffByDefault(): void {
    $this->pick('en', $this->pages['first']);
    $this->config(FrontPage::CONFIG_NAME)->set('config_page_type', 'settings')->set('field', 'field_front')->save();

    $this->assertFront('site en', '/');
    $this->assertNull($this->frontPage()->path('en'));
    $this->assertSame([], $this->frontPage()->loadOverrides(['system.site']));
    $this->assertNotContains(FrontPage::CACHE_TAG, \Drupal::config('system.site')->getCacheTags());
  }

  /**
   * Each language shows its own page, to a visitor and to a user.
   */
  public function testEachLanguageHasItsPage(): void {
    $this->turnOn();
    $this->pick('en', $this->pages['first']);
    $this->pick('cs', $this->pages['second']);

    foreach ([FALSE, TRUE] as $signed_in) {
      if ($signed_in) {
        $this->setCurrentUser($this->createUser(['access content']));
      }
      $this->assertFront('first en', '/');
      $this->assertFront('second cs', '/cs');
      // Each page is the front page only in its own language.
      $this->assertNotFront('first cs', '/cs/node/' . $this->pages['first']->id());
      $this->assertNotFront('second en', '/node/' . $this->pages['second']->id());
      $this->assertNotFront('site en', '/node/' . $this->pages['site']->id());
    }

    // The second answer comes from the page cache.
    $this->setCurrentUser(new AnonymousUserSession());
    $this->request('/cs');
    $response = $this->assertFront('second cs', '/cs');
    $this->assertSame('HIT', $response->headers->get('X-Drupal-Cache'));

    // What is stored does not change, so a config export does not either.
    $stored = \Drupal::configFactory()->getEditable('system.site');
    $this->assertSame('/node/' . $this->pages['site']->id(), $stored->get('page.front'));
  }

  /**
   * The picked page wins over a translated front page of the site.
   */
  public function testWinsOverTheTranslatedSetting(): void {
    $this->turnOn();
    $manager = \Drupal::languageManager();
    $this->assertInstanceOf(ConfigurableLanguageManagerInterface::class, $manager);
    $manager->getLanguageConfigOverride('cs', 'system.site')
      ->set('page.front', '/node/' . $this->pages['first']->id())
      ->save();

    $this->assertFront('first cs', '/cs');
    $this->pick('cs', $this->pages['second']);
    $this->assertFront('second cs', '/cs');
  }

  /**
   * A change of the field shows at once, on the old page and on the new one.
   */
  public function testChangeOfTheField(): void {
    $this->turnOn();
    $page = $this->pick('en', $this->pages['first']);
    $this->pick('cs', $this->pages['second']);
    foreach (['/', '/', '/cs', '/node/1', '/node/2', '/node/3'] as $path) {
      $this->request($path);
    }

    $page->set('field_front', $this->pages['second'])->save();

    $this->assertFront('second en', '/');
    $this->assertFront('second cs', '/cs');
    $this->assertNotFront('first en', '/node/' . $this->pages['first']->id());
    $this->assertFront('second en', '/node/' . $this->pages['second']->id());

    // The page of the site takes over, and its own address knows it.
    $this->assertNotFront('site en', '/node/' . $this->pages['site']->id());
    $page->set('field_front', NULL)->save();
    $this->assertFront('site en', '/');
    $this->assertFront('site en', '/node/' . $this->pages['site']->id());
    $page->set('field_front', $this->pages['first'])->save();
    $this->assertFront('first en', '/');
    $page->delete();
    $this->assertFront('site en', '/');
  }

  /**
   * A save of another setting on the same config page clears no page.
   */
  public function testOtherSettingsKeepTheCache(): void {
    $this->turnOn();
    $page = $this->pick('en', $this->pages['first']);
    $this->request('/');

    $page->set('label', 'Other')->save();

    $this->assertSame('HIT', $this->request('/')->headers->get('X-Drupal-Cache'));

    // Another flag of the same config object. The datalayer hook puts the tag
    // of that object on each page, so only the general tags can show it.
    $checksum = $this->container->get('cache_tags.invalidator.checksum');
    $before = $checksum->getCurrentChecksum(['rendered', 'http_response', 'route_match']);
    $this->config('drupal_kit.feature_flags')->set('menu_locations_log', FALSE)->save();
    $checksum->reset();
    $this->assertSame($before, $checksum->getCurrentChecksum(['rendered', 'http_response', 'route_match']));
    $this->config('drupal_kit.feature_flags')->set('front_page_per_language', FALSE)->save();
    $checksum->reset();
    $this->assertNotSame($before, $checksum->getCurrentChecksum(['rendered', 'http_response', 'route_match']));
  }

  /**
   * A text change of the picked page clears that page, and no other one.
   */
  public function testSaveOfThePickedPage(): void {
    $this->turnOn();
    $this->pick('en', $this->pages['first']);
    $this->pick('cs', $this->pages['second']);
    $this->request('/');
    $this->request('/cs');

    $this->pages['first']->set('title', 'new title')->save();

    $this->assertFront('new title', '/');
    $this->assertSame('HIT', $this->request('/cs')->headers->get('X-Drupal-Cache'));
    // The site name is on nearly every page, so it must not carry the tag.
    $this->assertNotContains(FrontPage::CACHE_TAG, \Drupal::config('system.site')->getCacheTags());
  }

  /**
   * A lookup that fails leaves the setting of the site, and a log entry.
   */
  public function testFailedLookup(): void {
    $this->turnOn();
    $this->pick('en', $this->pages['first']);
    $logger = new BufferingLogger();
    $this->container->get('logger.factory')->addLogger($logger);
    \Drupal::database()->schema()->dropTable('config_pages');
    \Drupal::configFactory()->reset('system.site');

    $this->assertSame('/node/' . $this->pages['site']->id(), \Drupal::config('system.site')->get('page.front'));
    $this->assertCount(1, $logger->cleanLogs());
  }

  /**
   * An access hook that reads the site settings does not hide the front page.
   *
   * The lookup runs before the first read of system.site in a request. The
   * read inside it gets the setting of the site, and must not leave it behind.
   */
  public function testAccessHookThatReadsTheSiteSettings(): void {
    $this->turnOn();
    $this->pick('en', $this->pages['first']);
    \Drupal::state()->set('front_page_test.read_site', TRUE);
    \Drupal::entityTypeManager()->getAccessControlHandler('node')->resetCache();
    \Drupal::configFactory()->reset();

    $this->assertFront('first en', '/');

    \Drupal::entityTypeManager()->getAccessControlHandler('node')->resetCache();
    \Drupal::configFactory()->reset();
    $path = '/node/' . $this->pages['first']->id();
    $this->assertSame($path, $this->frontPage()->path('en'));
    $this->assertSame($path, \Drupal::config('system.site')->get('page.front'));
  }

  /**
   * Another context of the config page type acts on cached pages.
   */
  public function testChangeOfTheConfigPageType(): void {
    $this->turnOn();
    $this->pick('en', $this->pages['first']);
    $this->assertFront('first en', '/');

    $this->setContexts(['language' => TRUE, 'domain' => TRUE]);
    $this->assertFront('site en', '/');

    $this->setContexts(['language' => TRUE]);
    $this->assertFront('first en', '/');
  }

  /**
   * A draft clears nothing; unpublishing from a draft clears the front page.
   */
  public function testUnpublishFromDraft(): void {
    $this->turnOn();
    $this->pick('en', $this->pages['first']);
    $this->assertFront('first en', '/');

    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $this->assertInstanceOf(NodeStorageInterface::class, $storage);
    $draft = $storage->createRevision($this->pages['first'], FALSE);
    $this->assertInstanceOf(NodeInterface::class, $draft);
    $draft->setUnpublished()->save();
    $this->assertFront('first en', '/');

    // The loaded draft and the saved revision are both unpublished, but the
    // page that visitors saw was not.
    $draft = $storage->loadRevision((int) $draft->getRevisionId());
    $this->assertInstanceOf(NodeInterface::class, $draft);
    $draft->setNewRevision();
    $draft->isDefaultRevision(TRUE);
    $draft->save();
    $this->assertFront('site en', '/');
  }

  /**
   * A page that a visitor cannot open leaves the setting of the site.
   */
  public function testPageClosedToVisitors(): void {
    $this->turnOn();
    $first = $this->pages['first'];
    $this->pick('en', $first);
    $this->pick('cs', $first);
    $this->assertFront('first en', '/');
    $this->assertFront('first cs', '/cs');

    $this->assertNotFront('site cs', '/cs/node/' . $this->pages['site']->id());
    $first->getTranslation('cs')->setUnpublished()->save();
    $this->assertFront('site cs', '/cs');
    $this->assertFront('site cs', '/cs/node/' . $this->pages['site']->id());
    $this->assertFront('first en', '/');
    // Also for a user who may see the unpublished page.
    $this->setCurrentUser($this->createUser(['access content', 'bypass node access']));
    $this->assertFront('site cs', '/cs');

    $first->getTranslation('cs')->setPublished()->save();
    $this->assertFront('first cs', '/cs');

    $first->removeTranslation('cs');
    $first->save();
    $this->assertFront('site cs', '/cs');

    $first->delete();
    $this->assertFront('site en', '/');
  }

  /**
   * A page that is closed to visitors by access leaves the setting too.
   */
  public function testPageWithoutAccess(): void {
    $this->turnOn();
    $this->pick('en', $this->pages['first']);
    $this->assertSame('/node/' . $this->pages['first']->id(), $this->frontPage()->path('en'));

    Role::load(RoleInterface::ANONYMOUS_ID)?->revokePermission('access content')->save();
    \Drupal::entityTypeManager()->getAccessControlHandler('node')->resetCache();

    $this->assertNull($this->frontPage()->path('en'));
  }

  /**
   * A type without a language context has one page for the whole site.
   */
  public function testTypeWithoutLanguages(): void {
    $this->turnOn();
    $this->setContexts([]);
    $this->pick(NULL, $this->pages['first']);

    $this->assertFront('first en', '/');
    $this->assertFront('first cs', '/cs');
  }

  /**
   * Wrong settings change nothing and break nothing.
   */
  public function testWrongSettings(): void {
    $this->turnOn();
    $this->pick('en', $this->pages['first']);
    $wrong = [
      ['', ''],
      ['none', 'field_front'],
      ['settings', 'none'],
      ['settings', 'label'],
      ['settings', ''],
    ];
    foreach ($wrong as [$type, $field]) {
      $this->config(FrontPage::CONFIG_NAME)->set('config_page_type', $type)->set('field', $field)->save();
      $this->assertNull($this->frontPage()->path('en'), "$type $field");
      $this->assertFront('site en', '/');
      $this->pages['first']->save();
    }
    $this->turnOn();
    $this->setContexts(['language' => TRUE, 'domain' => TRUE]);
    $this->assertNull($this->frontPage()->path('en'));
  }

  /**
   * Turning the flag on and off acts on pages that are cached already.
   */
  public function testTheFlagActsOnCachedPages(): void {
    $this->pick('en', $this->pages['first']);
    $this->assertFront('site en', '/');
    $this->turnOn();
    $this->assertFront('first en', '/');
    $this->config('drupal_kit.feature_flags')->set('front_page_per_language', FALSE)->save();
    $this->assertFront('site en', '/');
  }

  /**
   * The breadcrumb does not list the front page under its own address.
   */
  public function testBreadcrumb(): void {
    $this->turnOn();
    $this->pick('en', $this->pages['first']);
    $this->pick('cs', $this->pages['second']);
    $storage = \Drupal::entityTypeManager()->getStorage('path_alias');
    foreach (['first', 'second'] as $name) {
      $id = $this->pages[$name]->id();
      $storage->create(['path' => "/node/$id", 'alias' => "/$name", 'langcode' => 'und'])->save();
    }
    $storage->create(['path' => '/node/' . $this->pages['site']->id(), 'alias' => '/second/sub', 'langcode' => 'und'])->save();

    // The parent of the address is the front page in Czech only.
    $this->assertSame(['/cs'], $this->breadcrumb('/cs/second/sub'));
    $this->assertSame(['/', '/second'], $this->breadcrumb('/second/sub'));
  }

  /**
   * The sitemap lists the front page once, as the address of the language.
   */
  public function testSitemap(): void {
    $this->turnOn();
    $this->pick('en', $this->pages['first']);
    $this->pick('cs', $this->pages['second']);
    $link = fn (NodeInterface $node, string $langcode): array => [
      'url' => "https://example.com/$langcode/node/" . $node->id(),
      'langcode' => $langcode,
      'meta' => ['path' => 'node/' . $node->id()],
    ];
    $links = [];
    foreach ($this->pages as $name => $node) {
      $links += ["$name en" => $link($node, 'en'), "$name cs" => $link($node, 'cs')];
    }

    \Drupal::moduleHandler()->invoke('drupal_kit', 'simple_sitemap_links_alter', [&$links, new \stdClass()]);

    $this->assertSame(['site en', 'site cs', 'first cs', 'second en'], array_keys($links));
  }

  /**
   * Adds a config page type with a reference field.
   *
   * @param array<string, bool> $contexts
   *   The contexts of the type.
   */
  protected function addConfigPageType(array $contexts): void {
    ConfigPagesType::create([
      'id' => 'settings',
      'label' => 'Settings',
      'context' => ['show_warning' => FALSE, 'group' => $contexts, 'fallback' => []],
      'menu' => ['path' => '', 'weight' => 0, 'description' => ''],
      'token' => FALSE,
    ])->save();
    FieldStorageConfig::create([
      'entity_type' => 'config_pages',
      'field_name' => 'field_front',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create([
      'entity_type' => 'config_pages',
      'bundle' => 'settings',
      'field_name' => 'field_front',
    ])->save();
  }

  /**
   * Changes the contexts of the config page type.
   *
   * @param array<string, bool> $contexts
   *   The contexts.
   */
  protected function setContexts(array $contexts): void {
    $type = ConfigPagesType::load('settings');
    $this->assertNotNull($type);
    $type->set('context', ['show_warning' => FALSE, 'group' => $contexts, 'fallback' => []])->save();
  }

  /**
   * Turns the feature on, as a project does.
   */
  protected function turnOn(): void {
    $this->config(FrontPage::CONFIG_NAME)->set('config_page_type', 'settings')->set('field', 'field_front')->save();
    $this->config('drupal_kit.feature_flags')->set('front_page_per_language', TRUE)->save();
  }

  /**
   * Picks the front page of a language, as an editor does.
   */
  protected function pick(?string $langcode, NodeInterface $node): ConfigPages {
    $page = ConfigPages::create([
      'type' => 'settings',
      'label' => 'Settings',
      'context' => serialize($langcode === NULL ? [] : [['language' => $langcode]]),
      'field_front' => $node,
    ]);
    $page->save();
    return $page;
  }

  /**
   * Asserts that an address shows a page as the front page.
   */
  protected function assertFront(string $title, string $path): Response {
    $response = $this->request($path);
    $this->assertSame(200, $response->getStatusCode(), $path);
    $this->assertStringContainsString("<title>$title", (string) $response->getContent(), $path);
    $this->assertSame('yes', $response->headers->get('X-Front'), $path);
    return $response;
  }

  /**
   * Asserts that an address shows a page that is not the front page.
   */
  protected function assertNotFront(string $title, string $path): void {
    $response = $this->request($path);
    $this->assertSame(200, $response->getStatusCode(), $path);
    $this->assertStringContainsString("<title>$title", (string) $response->getContent(), $path);
    $this->assertSame('no', $response->headers->get('X-Front'), $path);
  }

  /**
   * The links of the breadcrumb on an address.
   *
   * @return list<string>
   *   The addresses.
   */
  protected function breadcrumb(string $path): array {
    return explode(' ', (string) $this->request($path)->headers->get('X-Breadcrumb'));
  }

  /**
   * Requests an address, as a new process does.
   */
  protected function request(string $path): Response {
    \Drupal::languageManager()->reset();
    // These keep what they found out about the request before.
    $ids = array_filter(\Drupal::getContainer()->getServiceIds(), fn (string $id): bool => str_starts_with($id, 'http_middleware.'));
    foreach (['http_kernel', ...$ids] as $id) {
      $this->container->set($id, NULL);
    }
    // The matcher and the service that decorates it are built only once.
    $matcher = $this->container->get('path.matcher');
    while ($matcher !== NULL) {
      $class = new \ReflectionObject($matcher);
      foreach (['isCurrentFrontPage', 'frontPage'] as $property) {
        if ($class->hasProperty($property)) {
          $class->getProperty($property)->setValue($matcher, NULL);
        }
      }
      $matcher = $class->hasProperty('decorated') ? $class->getProperty('decorated')->getValue($matcher) : NULL;
    }
    $this->container->set('breadcrumb', NULL);
    $this->container->set('system.breadcrumb.default', NULL);
    $request = Request::create($path);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $kernel = $this->container->get('http_kernel');
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
  }

  /**
   * The service under test.
   */
  protected function frontPage(): FrontPage {
    return $this->container->get('drupal_kit.front_page');
  }

}
