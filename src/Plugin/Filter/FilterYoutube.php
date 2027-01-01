<?php

namespace Drupal\drupal_kit\Plugin\Filter;

use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\filter\Attribute\Filter;
use Drupal\filter\FilterProcessResult;
use Drupal\filter\Plugin\FilterBase;
use Drupal\filter\Plugin\FilterInterface;

/**
 * Provides a filter to embed YouTube videos.
 */
#[Filter(
  id: "filter_youtube",
  title: new TranslatableMarkup("Youtube Filter"),
  description: new TranslatableMarkup("Embed youtube"),
  type: FilterInterface::TYPE_TRANSFORM_IRREVERSIBLE,
)]
class FilterYoutube extends FilterBase {

  /**
   * {@inheritdoc}
   */
  public function process($text, $langcode) {

    $result = new FilterProcessResult($text);
    $document = Html::load($text);

    /** @var \DOMNodeList<\DOMElement> $paragraphs */
    $paragraphs = $document->getElementsByTagName('p');
    // Collect nodes first to avoid modifying the list during iteration.
    $nodes = [];
    foreach ($paragraphs as $node) {
      $nodes[] = $node;
    }

    foreach ($nodes as $node) {
      if (is_string($node->nodeValue)) {
        if (filter_var($node->nodeValue, FILTER_VALIDATE_URL)) {
          // The address is text of an editor. Only a real YouTube host and an
          // ID of the characters YouTube uses give an iframe.
          $host = (string) parse_url($node->nodeValue, PHP_URL_HOST);
          if (preg_match('/(^|\.)(youtube\.com|youtube-nocookie\.com|youtu\.be)$/iD', $host)
            && preg_match('/[?&]v=([A-Za-z0-9_-]+)(?=[?&#]|$)/D', $node->nodeValue, $matches)) {
            $iframe = $document->createElement('iframe');
            $iframe->setAttribute('src', 'https://www.youtube.com/embed/' . $matches[1] . '?rel=0');
            $iframe->setAttribute('loading', 'lazy');
            $iframe->setAttribute('allow', 'accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture');
            $iframe->setAttribute('allowfullscreen', '');
            $wrapper = $document->createElement('div');
            $wrapper->setAttribute('class', 'ratio ratio-16x9 mb-4');
            $wrapper->appendChild($iframe);
            $node->parentNode?->replaceChild($wrapper, $node);
          }
        }
      }
    }

    $result->setProcessedText(Html::serialize($document));
    return $result;
  }

}
