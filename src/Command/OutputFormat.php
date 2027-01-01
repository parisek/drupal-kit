<?php

declare(strict_types=1);

namespace Drupal\drupal_kit\Command;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Yaml\Yaml;

/**
 * The values of `--format`, and what each one prints.
 *
 * Core has an enum of this name from Drupal 12.1, without the writing. The
 * commands support older versions, so the kit has its own.
 *
 * The layout of YAML and JSON is the one of the Drush formatters, which
 * printed this output before: scripts read it.
 *
 * @internal
 */
enum OutputFormat: string {

  case Table = 'table';
  case Json = 'json';
  case Yaml = 'yaml';

  /**
   * Writes a list of records that share the same keys.
   *
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output.
   * @param array<int, array<string, mixed>> $rows
   *   The records.
   */
  public function writeRows(OutputInterface $output, array $rows): void {
    if ($this !== self::Table) {
      $this->writeData($output, $rows);
      return;
    }
    if ($rows === []) {
      return;
    }
    $this->writeTable(
      $output,
      array_map(self::label(...), array_keys(reset($rows))),
      array_map(fn (array $row): array => array_map(self::cell(...), array_values($row)), $rows),
    );
  }

  /**
   * Writes one record.
   *
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output.
   * @param array<string, mixed> $values
   *   The values, keyed by name.
   */
  public function writeProperties(OutputInterface $output, array $values): void {
    if ($this !== self::Table) {
      $this->writeData($output, $values);
      return;
    }
    $rows = [];
    foreach ($values as $name => $value) {
      $rows[] = [self::label($name), self::cell($value)];
    }
    $this->writeTable($output, [], $rows);
  }

  /**
   * Writes data as JSON or YAML.
   *
   * The output is raw: content can hold text that looks like a console style
   * tag, and the console would remove it.
   *
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output.
   * @param array<int|string, mixed> $data
   *   The data.
   */
  private function writeData(OutputInterface $output, array $data): void {
    $text = $this === self::Json
      ? json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
      : Yaml::dump($data, PHP_INT_MAX, 2);
    $output->writeln($text, OutputInterface::OUTPUT_RAW);
  }

  /**
   * Writes a table.
   *
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output.
   * @param string[] $headers
   *   The headers, or none.
   * @param array<int, string[]> $rows
   *   The cells.
   */
  private function writeTable(OutputInterface $output, array $headers, array $rows): void {
    (new SymfonyStyle(new ArrayInput([]), $output))->createTable()
      ->setHeaders($headers)
      ->setRows($rows)
      ->render();
    $output->writeln('');
  }

  /**
   * Turns a key into a table label: `cache_tags` into `Cache tags`.
   */
  private static function label(string $key): string {
    return ucfirst(str_replace('_', ' ', $key));
  }

  /**
   * Turns a value into one table cell. A nested value is YAML on one line.
   */
  private static function cell(mixed $value): string {
    return OutputFormatter::escape(is_string($value) ? $value : Yaml::dump($value, 0));
  }

}
