<?php

namespace Drupal\Tests\drupal_kit\Unit\Plugin\Filter;

use Drupal\drupal_kit\Plugin\Filter\FilterYoutube;
use Drupal\filter\FilterProcessResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Drupal\drupal_kit\Plugin\Filter\FilterYoutube
 * @group drupal_kit
 */
class FilterYoutubeTest extends TestCase {

  /**
   * The filter plugin instance under test.
   *
   * @var \Drupal\drupal_kit\Plugin\Filter\FilterYoutube
   */
  protected FilterYoutube $filter;

  /**
   * Instantiates the filter plugin under test.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->filter = new FilterYoutube([], 'filter_youtube', ['provider' => 'drupal_kit']);
  }

  /**
   * @covers ::process
   */
  public function testReturnsFilterProcessResult(): void {
    $result = $this->filter->process('<p>plain text</p>', 'en');
    $this->assertInstanceOf(FilterProcessResult::class, $result);
  }

  /**
   * @covers ::process
   */
  public function testEmbedsYoutubeWatchUrlAsIframe(): void {
    $html = '<p>https://www.youtube.com/watch?v=dQw4w9WgXcQ</p>';
    $out = $this->filter->process($html, 'en')->getProcessedText();

    $this->assertStringContainsString('<iframe', $out);
    $this->assertStringContainsString('youtube.com/embed/dQw4w9WgXcQ', $out);
    $this->assertStringContainsString('ratio-16x9', $out);
    $this->assertStringContainsString('loading="lazy"', $out);
  }

  /**
   * @covers ::process
   */
  public function testLeavesNonYoutubeParagraphUnchanged(): void {
    $html = '<p>https://example.com/article</p>';
    $out = $this->filter->process($html, 'en')->getProcessedText();

    $this->assertStringNotContainsString('<iframe', $out);
    $this->assertStringContainsString('example.com/article', $out);
  }

  /**
   * @covers ::process
   */
  public function testLeavesNonUrlParagraphUnchanged(): void {
    $html = '<p>Watch this: youtube.com/watch?v=foo</p>';
    $out = $this->filter->process($html, 'en')->getProcessedText();

    $this->assertStringNotContainsString('<iframe', $out);
    $this->assertStringContainsString('Watch this', $out);
  }

  /**
   * @covers ::process
   */
  public function testIgnoresYoutubeUrlWithoutVideoId(): void {
    // youtu.* domain but no ?v= parameter — extractor finds nothing.
    $html = '<p>https://youtu.be/dQw4w9WgXcQ</p>';
    $out = $this->filter->process($html, 'en')->getProcessedText();

    // Current implementation only matches ?v= style URLs, so this should
    // be left alone (documents current behavior).
    $this->assertStringNotContainsString('<iframe', $out);
  }

  /**
   * @covers ::process
   */
  public function testProcessesMultipleYoutubeParagraphs(): void {
    $html = '<p>https://www.youtube.com/watch?v=AAA</p><p>between</p><p>https://www.youtube.com/watch?v=BBB</p>';
    $out = $this->filter->process($html, 'en')->getProcessedText();

    $this->assertStringContainsString('youtube.com/embed/AAA', $out);
    $this->assertStringContainsString('youtube.com/embed/BBB', $out);
    $this->assertStringContainsString('between', $out);
  }

  /**
   * @covers ::process
   */
  public function testNoOpWhenInputHasNoParagraphs(): void {
    $html = '<div>https://www.youtube.com/watch?v=dQw4w9WgXcQ</div>';
    $out = $this->filter->process($html, 'en')->getProcessedText();

    // Only <p> elements are scanned; URL in <div> is ignored.
    $this->assertStringNotContainsString('<iframe', $out);
  }

  /**
   * The markup of a valid link stays the same, byte for byte.
   *
   * @covers ::process
   */
  #[DataProvider('validLinks')]
  public function testMarkupOfValidLink(string $url, string $id): void {
    $out = $this->filter->process("<p>$url</p>", 'en')->getProcessedText();

    $this->assertSame(
      '<div class="ratio ratio-16x9 mb-4"><iframe src="https://www.youtube.com/embed/' . $id . '?rel=0" loading="lazy" allow="accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe></div>',
      $out,
    );
  }

  /**
   * Links that give a video, with the ID of the video.
   *
   * @return array<string, array{string, string}>
   *   The link as HTML and the ID.
   */
  public static function validLinks(): array {
    return [
      'www' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
      'no subdomain' => ['https://youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
      'mobile' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
      'short host' => ['https://youtu.be/?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
      'between other parameters' => ['https://www.youtube.com/watch?list=PL1&amp;v=a_b-c&amp;t=3', 'a_b-c'],
    ];
  }

  /**
   * A fragment is not a part of the ID.
   *
   * @covers ::process
   */
  public function testFragmentIsNotPartOfTheId(): void {
    $out = $this->filter->process('<p>https://www.youtube.com/watch?v=dQw4w9WgXcQ#t=3</p>', 'en')->getProcessedText();

    $this->assertStringContainsString('src="https://www.youtube.com/embed/dQw4w9WgXcQ?rel=0"', $out);
  }

  /**
   * A link with a malformed ID or a foreign host stays text.
   *
   * @covers ::process
   */
  #[DataProvider('refusedLinks')]
  public function testRefusedLinkStaysText(string $html): void {
    $out = $this->filter->process($html, 'en')->getProcessedText();

    $this->assertSame($html, $out);
  }

  /**
   * Links that must not give an iframe.
   *
   * @return array<string, array{string}>
   *   The paragraph.
   */
  public static function refusedLinks(): array {
    return [
      'quote in the ID' => ['<p>https://youtube.com/watch?v=abc"title="x</p>'],
      'tag in the ID' => ['<p>https://youtube.com/watch?v=abc"&gt;&lt;b&gt;x</p>'],
      'path in the ID' => ['<p>https://youtube.com/watch?v=../redirect</p>'],
      'encoded character in the ID' => ['<p>https://youtube.com/watch?v=abc%22</p>'],
      'youtu only in the path' => ['<p>https://example.com/youtube.com?v=abc</p>'],
      'host that ends like YouTube' => ['<p>https://notyoutube.com/watch?v=abc</p>'],
      'host that starts like YouTube' => ['<p>https://youtube.com.example.com/watch?v=abc</p>'],
      'YouTube as the user of another host' => ['<p>https://youtube.com@example.com/watch?v=abc</p>'],
    ];
  }

}
