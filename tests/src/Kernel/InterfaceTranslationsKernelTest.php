<?php

namespace Drupal\Tests\drupal_kit\Kernel;

use Drupal\Component\Gettext\PoStreamReader;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\KernelTests\KernelTestBase;
use Drupal\drupal_kit\Hook\LocaleTranslations;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\locale\LocaleProjectRepository;
use Drupal\locale\LocaleSource;

/**
 * Coverage for the shipped .po files and the project declaration.
 *
 * Two things can go wrong silently here. A .po file can drift away from the
 * source strings, leaving a translation nobody notices is missing. And the
 * project declaration can point at a path that does not exist, in which case
 * locale reports the project as checked and imports nothing.
 *
 * @group drupal_kit
 */
class InterfaceTranslationsKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'drupal_kit',
    'system',
    'user',
    'language',
    'locale',
    'file',
  ];

  /**
   * The languages the module ships.
   */
  protected const LANGUAGES = ['cs', 'sk', 'de', 'pl'];

  /**
   * Generic strings core also owns, deliberately left untranslated here.
   *
   * Locale stores a string globally by source and context, not per project,
   * so shipping an untagged translation for a word core already translates
   * would overwrite it site-wide on every import.
   */
  protected const CORE_OWNED = ['Advanced', 'Available', 'Back', 'Not available', 'Operations'];

  /**
   * The declaration resolves to a file that exists.
   */
  public function testTheProjectPointsAtRealFiles(): void {
    $this->installConfig(['locale']);
    $this->installSchema('locale', ['locale_file', 'locales_location', 'locales_source', 'locales_target']);
    ConfigurableLanguage::createFromLangcode('cs')->save();

    // locale.translation.inc is deprecated in 11.4 and replaced by these
    // services. The floor is ^11.4, so the services are always there and the
    // deprecated fallback this test used to carry is unreachable.
    $projects = $this->container->get(LocaleProjectRepository::class)->getAll();
    $this->assertArrayHasKey('drupal_kit', $projects, 'The module is its own translation project.');
    $source = $this->container->get(LocaleSource::class)->sourceBuild($projects['drupal_kit'], 'cs');
    $this->assertArrayHasKey('local', $source->files, 'A local file is offered.');
    $this->assertFileExists($this->root . '/' . $source->files['local']->uri);
  }

  /**
   * The path comes from the extension list, not from the info file.
   *
   * Asserting the hook's output against the same extension list the hook
   * reads proves nothing: on a normal checkout the module really is at
   * modules/contrib, so hardcoding that literal passes too. The stub below
   * moves the module somewhere else, which only the real lookup follows.
   *
   * The stub goes in BEFORE the first invoke, and the hook service is
   * dropped with it. The procedural version called
   * \Drupal::service('extension.list.module') on each invocation, so a
   * container swap at any point reached it. LocaleTranslations takes the
   * extension list as a constructor argument, so the swap only reaches a
   * copy built after it — invoking first would pin the real list and the
   * stub would change nothing. That is the migration's actual trade, not a
   * testing inconvenience: the dependency is declared once instead of
   * looked up every time.
   */
  public function testTheServerPatternFollowsTheRealModulePath(): void {
    // The stub subclasses the resolver rather than wrapping it through
    // __call(). It used to wrap: \Drupal::service() returns mixed, so a
    // duck-typed object was enough. A constructor argument is typed, and the
    // container rejects anything that is not really an ExtensionPathResolver.
    //
    // The parent constructor is deliberately not called. getPath() is the
    // only method this test reaches and it is overridden, delegating every
    // other extension to the real resolver, so no inherited state is read.
    $this->container->set('extension.path.resolver', new class($this->container->get('extension.path.resolver')) extends ExtensionPathResolver {

      /**
       * Wraps the real resolver.
       */
      public function __construct(protected ExtensionPathResolver $inner) {}

      /**
       * Reports a different path for this module, the real one for others.
       */
      public function getPath($type, $name): string {
        return $name === 'drupal_kit'
          ? 'somewhere/else/drupal_kit'
          : $this->inner->getPath($type, $name);
      }

    });
    $this->container->set(LocaleTranslations::class, NULL);

    $projects = [];
    $this->container->get('module_handler')->invoke('drupal_kit', 'locale_translation_projects_alter', [&$projects]);
    $this->assertSame([], $projects, 'An unknown project is left alone.');

    $projects = ['drupal_kit' => ['info' => ['interface translation server pattern' => 'modules/contrib/drupal_kit/translations/%language.po']]];
    $this->container->get('module_handler')->invoke('drupal_kit', 'locale_translation_projects_alter', [&$projects]);
    $this->assertSame(
      'somewhere/else/drupal_kit/translations/%language.po',
      $projects['drupal_kit']['info']['interface translation server pattern'],
    );
  }

  /**
   * The scanner reads the string shapes that really occur.
   *
   * Every assertion below is a shape a review found the scanner mishandling,
   * or one it was never asked about. A missed shape is a false green: the
   * parity check reports a complete catalogue while the string ships
   * untranslated, which is the failure this whole test class exists to stop.
   */
  public function testTheScannerReadsRealStringShapes(): void {
    $cases = [
      "t('plain')" => ['plain' => 'plain'],
      't("double quoted")' => ['double quoted' => 'double quoted'],
      '$this->t(\'method call\')' => ['method call' => 'method call'],
      'new TranslatableMarkup("markup")' => ['markup' => 'markup'],
      '@Translation("annotation")' => ['annotation' => 'annotation'],
      // An apostrophe is the reason a double-quoted literal gets written.
      't("it\'s done")' => ["it's done" => "it's done"],
      // Escapes, per quote style. A single-quoted PHP literal knows only
      // \' and \\; everything else is two characters, backslash included.
      "t('say \\'hi\\'')" => ["say 'hi'" => "say 'hi'"],
      "t('Wrapper\\ ID')" => ['Wrapper\ ID' => 'Wrapper\ ID'],
      't("a \\"q\\" b")' => ['a "q" b' => 'a "q" b'],
      't("line\\nbreak")' => ["line\nbreak" => "line\nbreak"],
    ];

    foreach ($cases as $code => $expected) {
      $this->assertSame($expected, $this->extractStrings("<?php $code;"), "Scanning: $code");
    }
  }

  /**
   * A context keeps a string apart, in either quote style.
   *
   * Locale identifies a string by source and context together, so the same
   * word under two contexts is two entries. A context the scanner cannot
   * read collapses them into one, and the catalogue looks complete while an
   * entry is missing.
   */
  public function testTheScannerReadsContextsInBothQuoteStyles(): void {
    $single = "\$this->t('Wrapper ID', [], ['context' => 'Review context']);";
    $double = '$this->t("Wrapper ID", [], ["context" => "Review context"]);';

    foreach ([$single, $double] as $code) {
      $this->assertSame(
        ["Review context\x04Wrapper ID" => 'Wrapper ID'],
        $this->extractStrings("<?php $code"),
        "Scanning: $code",
      );
    }

    // Same word, two contexts, two entries — never one.
    $both = "<?php \$this->t('Wrapper ID'); \$this->t('Wrapper ID', [], ['context' => 'Review context']);";
    $this->assertCount(2, $this->extractStrings($both));
  }

  /**
   * Every source string the module emits is translated in every language.
   *
   * @dataProvider languageProvider
   */
  public function testEveryStringIsTranslated(string $langcode): void {
    $sources = $this->sourceStrings();
    $entries = $this->poEntries($langcode);

    $missing = array_diff(array_keys($sources), array_keys($entries));
    $this->assertSame([], array_values($missing), "Untranslated in $langcode.");

    foreach ($entries as $key => $translation) {
      $this->assertNotSame('', $translation, "Empty translation for $key in $langcode.");
    }
  }

  /**
   * No .po entry translates a string the module does not emit.
   *
   * @dataProvider languageProvider
   */
  public function testNoOrphanEntries(string $langcode): void {
    $orphans = array_diff(array_keys($this->poEntries($langcode)), array_keys($this->sourceStrings()));

    $this->assertSame([], array_values($orphans), "Entries in $langcode.po that no source string matches.");
  }

  /**
   * The generic words core owns stay out of the files.
   *
   * @dataProvider languageProvider
   */
  public function testCoreOwnedStringsAreNotShipped(string $langcode): void {
    foreach (self::CORE_OWNED as $source) {
      $this->assertArrayNotHasKey($source, $this->poEntries($langcode), "$source must not be translated here.");
    }
  }

  /**
   * Placeholders survive translation.
   *
   * A dropped @date or :url does not fail anything at runtime; the message
   * simply loses the value it was written to carry.
   *
   * @dataProvider languageProvider
   */
  public function testPlaceholdersSurvive(string $langcode): void {
    $entries = $this->poEntries($langcode);

    foreach ($this->sourceStrings() as $key => $source) {
      preg_match_all('/[@%:][a-z_]+/', $source, $matches);
      foreach (array_unique($matches[0]) as $placeholder) {
        $this->assertStringContainsString($placeholder, $entries[$key] ?? '', "$placeholder lost in $langcode: $key");
      }
    }
  }

  /**
   * The languages the module ships.
   */
  public static function languageProvider(): array {
    return array_combine(self::LANGUAGES, array_map(fn($l) => [$l], self::LANGUAGES));
  }

  /**
   * Every translatable string in the module's PHP, keyed by context and text.
   */
  protected function sourceStrings(): array {
    $path = $this->root . '/' . $this->container->get('extension.list.module')->getPath('drupal_kit');
    // The module reaches the Drupal tree through symlinks in local dev, and
    // the iterator walks past a symlinked directory without this flag: src/
    // would be skipped and the scan would find almost nothing.
    $files = new \RegexIterator(
      new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($path, \FilesystemIterator::FOLLOW_SYMLINKS | \FilesystemIterator::SKIP_DOTS),
      ),
      '/\.(php|module|install)$/',
    );

    $strings = [];
    foreach ($files as $file) {
      if (str_contains($file->getPathname(), '/tests/') || str_contains($file->getPathname(), '/vendor/')) {
        continue;
      }
      $strings += $this->extractStrings(file_get_contents($file->getPathname()));
    }

    // The titles of pages and tabs are translatable too.
    foreach (['', '/modules/*'] as $directory) {
      foreach (glob($path . $directory . '/*.{routing,links.task}.yml', GLOB_BRACE) ?: [] as $file) {
        foreach (Yaml::decode((string) file_get_contents($file)) as $definition) {
          $title = $definition['title'] ?? $definition['defaults']['_title'] ?? NULL;
          if (is_string($title)) {
            $strings[$this->key($title, '')] = $title;
          }
        }
      }
    }

    return array_diff($strings, self::CORE_OWNED);
  }

  /**
   * The translatable strings in one chunk of PHP, keyed by context and text.
   *
   * Pure, so testTheScannerReadsRealStringShapes can hold it to account.
   * A scanner that quietly misses a shape reports a complete catalogue over
   * an incomplete one, which is worse than having no check at all.
   */
  protected function extractStrings(string $code): array {
    $strings = [];

    // t('…'), $this->t('…'), new TranslatableMarkup('…'), in either quote
    // style. Drupal's standard prefers single quotes, but nothing enforces
    // it on a string that contains an apostrophe.
    preg_match_all("/(?:TranslatableMarkup|->t|[^a-zA-Z_>]t)\\(\\s*(['\"])((?:(?!\\1)[^\\\\]|\\\\.)*)\\1(.*?)\\)/s", $code, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
      // Unescape the way PHP does for that quote style, and no further. A
      // single-quoted literal knows only \' and \\, so running the
      // double-quoted rules over it turns a literal backslash-n into a
      // newline and silently renames the string.
      $source = $match[1] === "'"
        ? str_replace(["\\'", '\\\\'], ["'", '\\'], $match[2])
        : stripcslashes($match[2]);
      $context = preg_match("/['\"]context['\"]\\s*=>\\s*['\"]([^'\"]+)['\"]/", $match[3], $ctx) ? $ctx[1] : '';
      $strings[$this->key($source, $context)] = $source;
    }

    // @Translation("…") inside a plugin annotation. These live in a
    // docblock, so no PHP-level scan sees them, and locale extracts them
    // all the same: a filter's title and description reach the text-format
    // admin page.
    preg_match_all('/@Translation\\(\\s*"((?:[^"\\\\]|\\\\.)*)"/', $code, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
      $source = str_replace(['\\"', '\\\\'], ['"', '\\'], $match[1]);
      $strings[$this->key($source, '')] = $source;
    }

    return $strings;
  }

  /**
   * The entries of one shipped .po file, keyed the same way.
   */
  protected function poEntries(string $langcode): array {
    $path = $this->root . '/' . $this->container->get('extension.list.module')->getPath('drupal_kit');
    $reader = new PoStreamReader();
    $reader->setLangcode($langcode);
    $reader->setURI($path . '/translations/' . $langcode . '.po');
    $reader->open();

    $entries = [];
    $duplicates = [];
    while ($item = $reader->readItem()) {
      $key = $this->key($item->getSource(), $item->getContext());
      if (isset($entries[$key])) {
        $duplicates[] = $key;
      }
      $entries[$key] = $item->getTranslation();
    }

    // A repeated msgid is a fatal error to msgfmt, and silently the last
    // one wins in an array. Without this the catalogue could be invalid
    // and every assertion below would still pass.
    $this->assertSame([], $duplicates, "Repeated entries in $langcode.po.");

    return $entries;
  }

  /**
   * Locale identifies a string by source and context together.
   */
  protected function key(string $source, string $context): string {
    return $context === '' ? $source : $context . "\x04" . $source;
  }

}
