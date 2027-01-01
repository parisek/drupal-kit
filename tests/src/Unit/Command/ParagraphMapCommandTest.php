<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Unit\Command;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\drupal_kit_paragraphs\Command\ParagraphMapCommand;
use Drupal\drupal_kit_paragraphs\Mapper\ParagraphComponentMapperInterface;
use Drupal\drupal_kit_paragraphs\Mapping\ParagraphMapping;
use Drupal\paragraphs\ParagraphInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

require_once dirname(__DIR__, 3) . '/fixtures/stubs/ParagraphInterface.php';

/**
 * Unit tests for `drupal-kit:paragraph-map`.
 *
 * @coversDefaultClass \Drupal\drupal_kit_paragraphs\Command\ParagraphMapCommand
 * @group drupal_kit
 */
final class ParagraphMapCommandTest extends TestCase {

  /**
   * Builds a paragraph double of the hero bundle.
   */
  private function paragraph(string $langcode): ParagraphInterface&MockObject {
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn($langcode);
    $paragraph = $this->createMock(ParagraphInterface::class);
    $paragraph->method('id')->willReturn('7');
    $paragraph->method('bundle')->willReturn('hero');
    $paragraph->method('language')->willReturn($language);

    return $paragraph;
  }

  /**
   * Builds a tester over one stored paragraph.
   *
   * @param \Drupal\paragraphs\ParagraphInterface|null $stored
   *   What the storage returns.
   * @param \Drupal\drupal_kit_paragraphs\Mapper\ParagraphComponentMapperInterface|null $mapper
   *   The mapper. The default fails the test when it is called.
   */
  private function tester(?ParagraphInterface $stored, ?ParagraphComponentMapperInterface $mapper = NULL): CommandTester {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with(7)->willReturn($stored);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('paragraph')->willReturn($storage);
    if ($mapper === NULL) {
      $mapper = $this->createMock(ParagraphComponentMapperInterface::class);
      $mapper->expects($this->never())->method('map');
    }

    return new CommandTester(new ParagraphMapCommand($manager, $mapper));
  }

  /**
   * The report of a translation holds the mapping, with values made printable.
   */
  public function testReportsTheTranslation(): void {
    $translation = $this->paragraph('de');
    $paragraph = $this->paragraph('cs');
    $paragraph->method('hasTranslation')->with('de')->willReturn(TRUE);
    $paragraph->method('getTranslation')->with('de')->willReturn($translation);

    $deep = 'leaf';
    for ($i = 0; $i < 10; $i++) {
      $deep = [$deep];
    }
    $mapping = (new ParagraphMapping('hero'))
      ->setTemplate('hero')
      ->set('title', 'Hello')
      ->set('object', new \stdClass())
      ->set('deep', $deep)
      ->recordOrigin('title', 'framework')
      ->setSource('definition', 'themes/custom/x/hero.yaml');
    $mapper = $this->createMock(ParagraphComponentMapperInterface::class);
    $mapper->expects($this->once())->method('map')->with($translation, 'teaser')->willReturn($mapping);

    $tester = $this->tester($paragraph, $mapper);
    $code = $tester->execute(['id' => '7', '--langcode' => 'de', '--view-mode' => 'teaser', '--format' => 'json']);

    $this->assertSame(Command::SUCCESS, $code);
    $report = json_decode($tester->getDisplay(), TRUE);
    $this->assertSame([
      'paragraph',
      'bundle',
      'langcode',
      'view_mode',
      'component',
      'template',
      'definition_file',
      'component_php_file',
      'origins',
      'diagnostics',
      'cache_tags',
      'cache_contexts',
      'cache_max_age',
      'content',
    ], array_keys($report));
    $this->assertSame('7', $report['paragraph']);
    $this->assertSame('de', $report['langcode']);
    $this->assertSame('themes/custom/x/hero.yaml', $report['definition_file']);
    $this->assertNull($report['component_php_file']);
    $this->assertSame(['title' => ['framework']], $report['origins']);
    $this->assertSame('Hello', $report['content']['title']);
    $this->assertSame('[stdClass]', $report['content']['object']);
    $this->assertStringContainsString('[too deep]', (string) json_encode($report['content']['deep']));
  }

  /**
   * A paragraph that does not exist is an error.
   */
  public function testMissingParagraphThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Paragraph 7 does not exist.');
    $this->tester(NULL)->execute(['id' => '7']);
  }

  /**
   * A missing translation is an error.
   */
  public function testMissingTranslationThrows(): void {
    $paragraph = $this->paragraph('cs');
    $paragraph->method('hasTranslation')->willReturn(FALSE);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Paragraph 7 has no de translation.');
    $this->tester($paragraph)->execute(['id' => '7', '--langcode' => 'de']);
  }

}
