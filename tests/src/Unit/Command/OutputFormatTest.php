<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_kit\Unit\Command;

use Drupal\drupal_kit\Command\OutputFormat;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Pins what the commands print in each format.
 *
 * Scripts read this output. YAML and JSON must keep the layout that the
 * commands had while Drush formatted it.
 *
 * @coversDefaultClass \Drupal\drupal_kit\Command\OutputFormat
 * @group drupal_kit
 */
final class OutputFormatTest extends TestCase {

  private const ROWS = [
    ['name' => 'a.b', 'action' => 'CREATE', 'reason' => 'does not exist yet'],
  ];

  /**
   * Rows as YAML.
   *
   * @covers ::writeRows
   */
  public function testRowsAsYaml(): void {
    $output = new BufferedOutput();
    OutputFormat::Yaml->writeRows($output, self::ROWS);

    $this->assertSame("-\n  name: a.b\n  action: CREATE\n  reason: 'does not exist yet'\n\n", $output->fetch());
  }

  /**
   * Rows as JSON, with readable slashes.
   *
   * @covers ::writeRows
   */
  public function testRowsAsJson(): void {
    $output = new BufferedOutput();
    OutputFormat::Json->writeRows($output, [['file' => 'themes/custom/a.php']]);

    $this->assertSame("[\n    {\n        \"file\": \"themes/custom/a.php\"\n    }\n]\n", $output->fetch());
  }

  /**
   * Rows as a table with one header for each key.
   *
   * @covers ::writeRows
   */
  public function testRowsAsTable(): void {
    $output = new BufferedOutput();
    OutputFormat::Table->writeRows($output, self::ROWS);

    $text = $output->fetch();
    $this->assertMatchesRegularExpression('/Name\s+Action\s+Reason/', $text);
    $this->assertMatchesRegularExpression('/a\.b\s+CREATE\s+does not exist yet/', $text);
  }

  /**
   * An empty list of rows is valid output in each format.
   *
   * @covers ::writeRows
   */
  public function testNoRows(): void {
    $output = new BufferedOutput();
    OutputFormat::Json->writeRows($output, []);
    $this->assertSame("[]\n", $output->fetch());

    OutputFormat::Table->writeRows($output, []);
    $this->assertSame('', trim($output->fetch()));
  }

  /**
   * Properties as YAML.
   *
   * @covers ::writeProperties
   */
  public function testPropertiesAsYaml(): void {
    $output = new BufferedOutput();
    OutputFormat::Yaml->writeProperties($output, [
      'paragraph' => '1',
      'origins' => ['title' => ['framework']],
      'diagnostics' => [],
      'changed' => TRUE,
    ]);

    $this->assertSame("paragraph: '1'\norigins:\n  title:\n    - framework\ndiagnostics: {  }\nchanged: true\n\n", $output->fetch());
  }

  /**
   * A table cell holds a nested value and a boolean in readable form.
   *
   * @covers ::writeProperties
   */
  public function testPropertiesAsTable(): void {
    $output = new BufferedOutput();
    OutputFormat::Table->writeProperties($output, [
      'cache_tags' => ['paragraph:1'],
      'changed' => TRUE,
      'template' => NULL,
    ]);

    $text = $output->fetch();
    $this->assertStringContainsString("['paragraph:1']", $text);
    $this->assertMatchesRegularExpression('/Changed\s+true/', $text);
    $this->assertMatchesRegularExpression('/Cache tags\s/', $text);
  }

  /**
   * Content that looks like a console style tag is printed as it is.
   *
   * @covers ::writeProperties
   */
  public function testStyleTagsInContentStay(): void {
    foreach (OutputFormat::cases() as $format) {
      $output = new BufferedOutput();
      $format->writeProperties($output, ['content' => '<info>x</info>']);
      $this->assertStringContainsString('<info>x</info>', $output->fetch(), $format->value);
    }
  }

  /**
   * Content that JSON cannot hold is an error, not an empty output.
   *
   * @covers ::writeProperties
   */
  public function testInvalidJsonContentThrows(): void {
    $this->expectException(\JsonException::class);
    OutputFormat::Json->writeProperties(new BufferedOutput(), ['content' => "\xB1"]);
  }

}
