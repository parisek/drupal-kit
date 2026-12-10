<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Kernel\Services;

use Drupal\Component\Serialization\Yaml;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Site\Settings;
use Drupal\KernelTests\KernelTestBase;
use Drupal\drupal_kit\Services\ConfigApplier;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;

/**
 * Kernel tests for the UUID a created config entity gets.
 *
 * A slice file has no uuid. When the site's sync directory holds the same
 * name with a uuid, the created entity takes that uuid, so `config/sync`
 * and the active config agree on every environment.
 *
 * @group drupal_kit
 */
final class ConfigApplierSyncUuidKernelTest extends KernelTestBase {

  private const TYPE_UUID = '0b3f2c1e-7d4a-4c8e-9f61-2a5b8c7d9e01';

  private const STORAGE_UUID = '5e9a1d2c-3b4f-4a6e-8c7d-1f2e3a4b5c6d';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_kit', 'system', 'user', 'field', 'text', 'node'];

  /**
   * The ConfigApplier service under test.
   */
  protected ConfigApplier $configApplier;

  /**
   * The shared fixture config, read from tests/fixtures/config.
   */
  protected FileStorage $fixtures;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field']);

    $this->configApplier = $this->container->get('drupal_kit.config_applier');
    $this->fixtures = new FileStorage(__DIR__ . '/../../../fixtures/config');
  }

  /**
   * The three fixture config names.
   *
   * @return string[]
   *   The config names.
   */
  private function names(): array {
    return [
      'node.type.kit_page',
      'field.storage.node.field_kit_teaser',
      'field.field.node.kit_page.field_kit_teaser',
    ];
  }

  /**
   * Builds a slice directory with every fixture name.
   *
   * @param array<string, string> $uuids
   *   Name => uuid to write into the slice file of that name.
   *
   * @return string
   *   The slice directory.
   */
  private function slice(array $uuids = []): string {
    $dir = sys_get_temp_dir() . '/' . $this->getRandomGenerator()->name();
    mkdir($dir);
    $target = new FileStorage($dir);
    foreach ($this->names() as $name) {
      $record = $this->fixtures->read($name);
      $this->assertIsArray($record);
      $this->assertArrayNotHasKey('uuid', $record);
      if (isset($uuids[$name])) {
        $record = ['uuid' => $uuids[$name]] + $record;
      }
      $target->write($name, $record);
    }
    file_put_contents("$dir/slice.yml", Yaml::encode(['names' => $this->names()]));
    return $dir;
  }

  /**
   * Writes a fixture into the sync storage, as `drush cex` would.
   *
   * @param string $name
   *   The fixture config name.
   * @param string|null $uuid
   *   The uuid to export, or NULL for a record without one.
   */
  private function exportToSync(string $name, ?string $uuid): void {
    $record = $this->fixtures->read($name);
    $this->assertIsArray($record);
    if ($uuid !== NULL) {
      $record = ['uuid' => $uuid] + $record;
    }
    $this->syncStorage()->write($name, $record);
  }

  /**
   * The site's sync storage.
   */
  private function syncStorage(): StorageInterface {
    $storage = $this->container->get('config.storage.sync');
    $this->assertInstanceOf(StorageInterface::class, $storage);
    return $storage;
  }

  /**
   * A created entity takes the uuid of its sync record.
   */
  public function testCreateReusesTheSyncUuid(): void {
    $this->exportToSync('node.type.kit_page', self::TYPE_UUID);
    $this->exportToSync('field.storage.node.field_kit_teaser', self::STORAGE_UUID);

    $this->configApplier->applySlice($this->slice());

    $this->assertSame(self::TYPE_UUID, NodeType::load('kit_page')?->uuid());
    $this->assertSame(self::STORAGE_UUID, FieldStorageConfig::loadByName('node', 'field_kit_teaser')?->uuid());
  }

  /**
   * The sync record wins even when its other values differ from the slice.
   *
   * A later label change that the site exported must not stop the reuse:
   * the config name is the identity, the uuid belongs to it.
   */
  public function testCreateReusesTheSyncUuidWhenTheRecordDiffers(): void {
    $record = $this->fixtures->read('node.type.kit_page');
    $this->assertIsArray($record);
    $this->syncStorage()->write('node.type.kit_page', ['uuid' => self::TYPE_UUID, 'name' => 'Renamed later'] + $record);

    $this->configApplier->applySlice($this->slice());

    $type = NodeType::load('kit_page');
    $this->assertInstanceOf(NodeType::class, $type);
    $this->assertSame(self::TYPE_UUID, $type->uuid());
    $this->assertNotSame('Renamed later', $type->label());
  }

  /**
   * No sync record, or one without a uuid, gives a fresh uuid as before.
   */
  public function testNoSyncUuidGivesNewUuid(): void {
    $this->exportToSync('node.type.kit_page', NULL);

    $this->configApplier->applySlice($this->slice());

    $typeUuid = NodeType::load('kit_page')?->uuid();
    $fieldUuid = FieldConfig::loadByName('node', 'kit_page', 'field_kit_teaser')?->uuid();
    $this->assertTrue(Uuid::isValid((string) $typeUuid));
    $this->assertTrue(Uuid::isValid((string) $fieldUuid));
  }

  /**
   * A uuid in the slice file wins over the sync record.
   */
  public function testSliceUuidWinsOverTheSyncUuid(): void {
    $sliceUuid = 'c4d5e6f7-0a1b-4c2d-8e3f-9a0b1c2d3e4f';
    $this->exportToSync('node.type.kit_page', self::TYPE_UUID);

    $this->configApplier->applySlice($this->slice(['node.type.kit_page' => $sliceUuid]));

    $this->assertSame($sliceUuid, NodeType::load('kit_page')?->uuid());
  }

  /**
   * A sync uuid that another entity holds is not reused.
   *
   * Core refuses to save a second entity with the same uuid. Reusing it would
   * throw after the slice wrote its first entries, so the entity gets a fresh
   * uuid and the whole slice is created.
   */
  public function testSyncUuidHeldByAnotherEntityGivesNewUuid(): void {
    NodeType::create(['type' => 'other', 'name' => 'Other', 'uuid' => self::TYPE_UUID])->save();
    $this->exportToSync('node.type.kit_page', self::TYPE_UUID);

    $plan = $this->configApplier->applySlice($this->slice());

    $this->assertSame(
      [ConfigApplier::ACTION_CREATE, ConfigApplier::ACTION_CREATE, ConfigApplier::ACTION_CREATE],
      array_column($plan, 'action'),
    );
    $uuid = NodeType::load('kit_page')?->uuid();
    $this->assertNotSame(self::TYPE_UUID, $uuid);
    $this->assertTrue(Uuid::isValid((string) $uuid));
    $this->assertNotNull(FieldConfig::loadByName('node', 'kit_page', 'field_kit_teaser'));
  }

  /**
   * A site without a sync directory still applies the slice.
   */
  public function testUndefinedSyncDirectoryGivesNewUuid(): void {
    $settings = Settings::getAll();
    unset($settings['config_sync_directory']);
    new Settings($settings);
    $this->container->set('config.storage.sync', NULL);

    $this->configApplier->applySlice($this->slice());

    $this->assertTrue(Uuid::isValid((string) NodeType::load('kit_page')?->uuid()));
  }

}
