<?php

namespace Drupal\Tests\drupal_kit\Kernel\Services;

use Drupal\Tests\drupal_kit\Kernel\EntityHelperMediaFieldsKernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;

/**
 * @coversDefaultClass \Drupal\drupal_kit\Services\EntityHelper
 * @group drupal_kit
 */
class EntityHelperMediaFieldKernelTest extends EntityHelperMediaFieldsKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'drupal_kit',
    'system',
    'user',
    'field',
    'node',
    'text',
    'filter',
    'file',
    'image',
    'media',
    'language',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The permission core gives to every visitor when it installs Media.
    $this->setUpCurrentUser([], ['view media']);
    // Pre-create the image media type so the field can reference it.
    $this->createMediaType('image', ['id' => 'image']);
    $this->attachField('illustration', 'entity_reference', [
      'target_type' => 'media',
    ], [
      'handler' => 'default:media',
      'handler_settings' => ['target_bundles' => ['image' => 'image']],
    ]);
  }

  /**
   * @covers ::getMediaField
   */
  public function testGetMediaFieldReturnsImageArrayFromReferencedMedia(): void {
    $file = $this->createTestPngFile('m.png');
    $media = $this->createTestImageMedia($file);

    $node = $this->createTestNode([
      'field_illustration' => ['target_id' => $media->id()],
    ]);

    $result = $this->entityHelper->getMediaField($node, 'illustration');
    // getMediaField dispatches by bundle; image bundle calls generateMediaImage
    // which returns array-of-images. normalizeReturnValue might unwrap if
    // single. Walk down to find an image with the 'src' key.
    $image = $result;
    while (is_array($image) && !isset($image['src']) && isset($image[0])) {
      $image = $image[0];
    }

    $this->assertIsArray($image);
    $this->assertArrayHasKey('src', $image);
    $this->assertStringContainsString('m.png', $image['src']);
  }

  /**
   * @covers ::getMediaField
   */
  public function testGetMediaFieldBubblesMediaCacheTagIntoCollector(): void {
    $file = $this->createTestPngFile('cache.png');
    $media = $this->createTestImageMedia($file);

    $node = $this->createTestNode([
      'field_illustration' => ['target_id' => $media->id()],
    ]);

    $this->entityHelper->getMediaField($node, 'illustration');
    $tags = $this->entityHelper->collectCacheMetadata()->getCacheTags();

    $this->assertContains('media:' . $media->id(), $tags);
  }

  /**
   * @covers ::getMediaField
   */
  public function testGetMediaFieldEmptyReturnsEmpty(): void {
    $node = $this->createTestNode();
    $result = $this->entityHelper->getMediaField($node, 'illustration');
    $this->assertTrue($result === [] || $result === '');
  }

  /**
   * @covers ::getMediaField
   */
  public function testGetMediaFieldMissingFieldReturnsFalse(): void {
    $node = $this->createTestNode();
    $this->assertFalse($this->entityHelper->getMediaField($node, 'nonexistent'));
  }

  /**
   * Creates an image media and a node that references it.
   *
   * @param bool $published
   *   Whether the media is published.
   * @param int|null $owner
   *   The owner of the media, or NULL for the current user.
   *
   * @return array{\Drupal\media\MediaInterface, \Drupal\node\NodeInterface}
   *   The media and the node.
   */
  private function createMediaAndNode(bool $published, ?int $owner = NULL): array {
    $media = $this->createTestImageMedia($this->createTestPngFile('secret.png'));
    if ($owner !== NULL) {
      $media->setOwnerId($owner);
    }
    $published ? $media->setPublished() : $media->setUnpublished();
    $media->save();
    return [$media, $this->createTestNode(['field_illustration' => ['target_id' => $media->id()]])];
  }

  /**
   * Asserts that the field gives the image, or that it gives nothing.
   */
  private function assertImage(?string $file, NodeInterface $node): void {
    $result = $this->entityHelper->getMediaField($node, 'illustration', ['return_format' => 'array']);
    if ($file === NULL) {
      $this->assertSame([], $result);
      return;
    }
    $this->assertCount(1, $result);
    $this->assertStringContainsString($file, $result[0][0]['src']);
  }

  /**
   * A visitor does not get the file of unpublished media.
   *
   * @covers ::getMediaField
   */
  public function testUnpublishedMediaIsHiddenFromVisitor(): void {
    [$media, $node] = $this->createMediaAndNode(FALSE, 1);

    $this->assertImage(NULL, $node);
    $this->assertSame([], $this->entityHelper->getMediaField($node, 'illustration'));

    // The answer ends when the media is published or the permissions differ.
    $cache = $this->entityHelper->collectCacheMetadata();
    $this->assertContains('media:' . $media->id(), $cache->getCacheTags());
    $this->assertContains('user.permissions', $cache->getCacheContexts());

    $media->setPublished()->save();
    $this->container->get('entity_type.manager')->getAccessControlHandler('media')->resetCache();
    $this->assertImage('secret.png', $this->reload($node));
  }

  /**
   * Who may view unpublished media still gets it, and it is not shared.
   *
   * @covers ::getMediaField
   */
  public function testUnpublishedMediaIsShownToWhoMayViewIt(): void {
    $owner = $this->setUpCurrentUser([], ['view media', 'view own unpublished media']);
    [, $node] = $this->createMediaAndNode(FALSE, (int) $owner->id());

    $this->assertImage('secret.png', $node);
    $this->assertContains('user', $this->entityHelper->collectCacheMetadata()->getCacheContexts());

    $this->setUpCurrentUser([], ['administer media']);
    $this->assertImage('secret.png', $node);

    $this->setUpCurrentUser([], ['view media', 'view own unpublished media']);
    $this->assertImage(NULL, $node);
  }

  /**
   * Published media needs the "view media" permission.
   *
   * @covers ::getMediaField
   */
  public function testPublishedMediaNeedsViewPermission(): void {
    [, $node] = $this->createMediaAndNode(TRUE, 1);
    $this->assertImage('secret.png', $node);
    $this->assertContains('user.permissions', $this->entityHelper->collectCacheMetadata()->getCacheContexts());

    $this->setUpCurrentUser([], ['access content']);
    $this->assertImage(NULL, $node);
  }

  /**
   * The translation that the page shows decides, not the default language.
   *
   * @covers ::getMediaField
   */
  public function testAccessOfTheShownTranslationDecides(): void {
    ConfigurableLanguage::createFromLangcode('en')->save();
    $czech = ConfigurableLanguage::createFromLangcode('cs');
    $czech->save();
    [$media, $node] = $this->createMediaAndNode(TRUE, 1);
    $source_field = $media->getSource()->getConfiguration()['source_field'];
    $translation = $media->addTranslation('cs', [
      'name' => 'cs',
      $source_field => ['target_id' => $this->createTestPngFile('cs.png')->id()],
    ]);
    assert($translation instanceof MediaInterface);
    $translation->setUnpublished()->setOwnerId(1)->save();

    $this->assertImage('secret.png', $this->reload($node));

    $this->config('system.site')->set('default_langcode', 'cs')->save();
    $this->container->get('language.default')->set($czech);
    $this->container->get('language_manager')->reset();
    // The second language rebuilt the container.
    $this->entityHelper = $this->container->get('drupal_kit.entity_helper');
    $this->assertImage(NULL, $this->reload($node));
    $this->assertContains('languages:language_content', $this->entityHelper->collectCacheMetadata()->getCacheContexts());

    // The other way round: the page shows the published translation although
    // the default one is not published.
    $media = $this->container->get('entity_type.manager')->getStorage('media')->load((int) $media->id());
    assert($media instanceof MediaInterface);
    $media->setUnpublished();
    $media->getTranslation('cs')->setPublished();
    $media->save();
    $this->container->get('entity_type.manager')->getAccessControlHandler('media')->resetCache();
    $this->assertImage('cs.png', $this->reload($node));
  }

  /**
   * Loads a node again, so its reference loads the media again.
   */
  private function reload(NodeInterface $node): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $loaded = $storage->load((int) $node->id());
    assert($loaded instanceof NodeInterface);
    return $loaded;
  }

}
