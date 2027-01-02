<?php

declare(strict_types=1);

namespace Drupal\drupal_kit\Services;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\ImageToolkit\ImageToolkitManager;
use Drupal\file\FileInterface;
use Drupal\image\Entity\ImageStyle;

/**
 * Image resizer service for generating responsive image variants.
 *
 * Provides functionality for creating multiple image derivatives with
 * different dimensions and image styles. Used by the resizer Twig filter.
 */
class Resizer {

  /**
   * Orientation buckets an orientation map may carry.
   */
  private const ORIENTATIONS = ['landscape', 'portrait', 'square'];

  /**
   * Half-width of the band around 1:1 that still counts as square.
   *
   * 0.1 means a 10 % departure from square in either direction is still
   * square, inclusive on both edges. A consumer that needs a different band
   * classifies the image itself and passes positional tuples.
   */
  private const ASPECT_TOLERANCE = 0.1;

  /**
   * The config object with the settings of the resizer.
   */
  public const CONFIG_NAME = 'drupal_kit.resizer';

  /**
   * Constructs a Resizer.
   *
   * These are the services this class used to fetch statically on every
   * call, seven times per invocation.
   *
   * The focal_point manager is optional: the module need not be installed, and
   * `@?` is how a YAML argument says "NULL when missing". The type is
   * therefore `?object` rather than the manager's class, which does not
   * exist without the module and cannot be named in a signature that must
   * load either way.
   */
  public function __construct(
    protected ImageToolkitManager $imageToolkitManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected ?object $focalPointManager = NULL,
  ) {}

  /**
   * Cached output format (avif, webp, or null for no conversion).
   */
  private ?string $outputFormat = NULL;

  /**
   * Whether the output format has been determined.
   */
  private bool $formatChecked = FALSE;

  /**
   * Get the preferred output format based on toolkit support.
   *
   * Checks if AVIF is supported, falls back to WebP, or returns NULL
   * if neither modern format is available.
   *
   * @return array{extension: string, mime: string}|null
   *   Format info array with 'extension' and 'mime' keys, or NULL.
   */
  private function getOutputFormat(): ?array {
    if (!$this->formatChecked) {
      $this->formatChecked = TRUE;
      $this->outputFormat = NULL;

      $toolkit = $this->imageToolkitManager->getDefaultToolkit();

      if ($toolkit) {
        $supported = $toolkit->getSupportedExtensions();

        if (\in_array('avif', $supported, TRUE)) {
          $this->outputFormat = 'avif';
        }
        elseif (\in_array('webp', $supported, TRUE)) {
          $this->outputFormat = 'webp';
        }
      }
    }

    return match ($this->outputFormat) {
      'avif' => ['extension' => 'avif', 'mime' => 'image/avif'],
      'webp' => ['extension' => 'webp', 'mime' => 'image/webp'],
      default => NULL,
    };
  }

  /**
   * Generate focal point hash for cache busting when focal point changes.
   *
   * @param string $image_uri
   *   The image URI (e.g., public://images/photo.jpg).
   *
   * @return string
   *   An 8-character hash based on focal point position, or empty string.
   */
  private function getFocalPointHash(string $image_uri): string {
    // The injected manager, not moduleExists(). They agree on every real
    // site, but they are different questions: one asks whether the
    // container knows the module, the other whether this object received
    // the service it is about to call. #137 made the same correction in
    // Requirements for the same reason.
    if ($this->focalPointManager === NULL) {
      return '';
    }

    $files = $this->entityTypeManager
      ->getStorage('file')
      ->loadByProperties(['uri' => $image_uri]);
    $file = reset($files);

    if (!$file instanceof FileInterface) {
      return '';
    }

    $crop_type = $this->configFactory->get('focal_point.settings')->get('crop_type');
    $crop = $this->focalPointManager->getCropEntity($file, $crop_type);

    if ($crop && !$crop->isNew()) {
      $position = $crop->position();
      return substr(md5($position['x'] . '-' . $position['y']), 0, 8);
    }

    return '';
  }

  /**
   * The static entry point this class has published since #44.
   *
   * Kept, and deliberately. RELEASING.md § Static utilities names it public
   * API and the README documents it for direct calls, so removing it would
   * be breaking. Measured before this change: nothing calls it that way -
   * not in this package beyond TwigExtension, and not in any of the three
   * consuming projects, which all reach it through the `|resizer` Twig
   * filter. So the facade costs one delegation and buys the promise.
   *
   * New code should take the drupal_kit.resizer service instead. This is
   * the one place left that reaches the container statically, and it does
   * so exactly once per call rather than seven times.
   *
   * Two preconditions this gained, both found by review rather than by
   * me. It needs a container at all, before the input guards run — so
   * `Resizer::resizer([], [])`, which used to answer on its own, no
   * longer does. And it needs THIS MODULE installed: the old body reached
   * only core services, so the class worked in any container where it
   * autoloaded, including a kernel test listing just system, file and
   * image. Now an uninstalled drupal_kit means ServiceNotFoundException.
   * Neither matters in production, where both hold by definition.
   *
   * @param array|mixed $images
   *   See resize().
   * @param array<int|string, mixed> $variants
   *   See resize().
   *
   * @return array<int, array{src: string, type: string, width: int|string|null, height: int|string|null, media?: string, srcset?: list<array{src: string, width: int}>, alt?: string, caption?: string, description?: string}>
   *   See resize().
   */
  public static function resizer(mixed $images, array $variants): array {
    return \Drupal::service('drupal_kit.resizer')->resize($images, $variants);
  }

  /**
   * Generate responsive image variants from a source image.
   *
   * Creates multiple image derivatives based on specified variants, applying
   * appropriate image effects (scale, crop, smart_crop, canvas) and converting
   * to modern format (AVIF if supported, WebP as fallback).
   *
   * @param array|mixed $images
   *   Either a single image data array OR an array of image arrays.
   *   When given an array of images, the LAST one is used as the source
   *   (callers historically pass the output of EntityHelper::getMediaField,
   *   which is an array-of-images). A single image is accepted too and
   *   wrapped via defensive coercion. The image array contains:
   *   - src: (string) Image source URL.
   *   - type: (string) MIME type.
   *   - width: (int) Original width.
   *   - height: (int) Original height.
   *   - alt: (string) Alt text.
   *   - caption: (string) Image caption.
   *   - description: (string) Image description.
   * @param array<int|string, mixed> $variants
   *   Either a list of variant configurations, each containing:
   *   - 0: (int) Target width.
   *   - 1: (int) Target height.
   *   - 2: (int) Media query min-width breakpoint.
   *   - 3: (string) Image style: 'default', 'crop', 'smart_crop', 'canvas'.
   *   Or a single orientation map keyed by landscape, portrait and square,
   *   each holding such a list. The map is chosen by the image's own aspect
   *   ratio; see self::selectVariants(). Both shapes reach the same code
   *   below, so nothing else in this method knows which one the caller used.
   *
   * @return array<int, array{src: string, type: string, width: int|string|null, height: int|string|null, media?: string, srcset?: list<array{src: string, width: int}>, alt?: string, caption?: string, description?: string}>
   *   Array of image variant data for use in picture/source elements. With
   *   factors in drupal_kit.resizer:srcset, a variant can also have `srcset`:
   *   the same cut at several sizes, ascending, its own file included.
   */
  public function resize(mixed $images, array $variants): array {
    $result = [];

    // Defensive coercion: accept either a single image (associative
    // array with 'src') or an array of images. Pre-v1.4.0 the code
    // did `is_countable + end()` which collapsed associative arrays
    // to whatever value was last (height/alt), producing a scalar
    // that broke the next isset('src') check — fragile for direct
    // callers. Now: if the input is a list, pick the last image;
    // if it's an assoc array with 'src', treat it as the single image.
    if (!is_array($images)) {
      return $result;
    }
    $image = isset($images['src']) ? $images : end($images);
    if (!is_array($image) || !isset($image['src']) || empty($image['src'])) {
      return $result;
    }

    $variants = self::selectVariants($variants, $image);

    // SVG images are not resized.
    if (($image['type'] ?? '') === 'image/svg+xml') {
      $result[] = $image;
      return $result;
    }

    $default_image = [
      'src' => $image['src'],
      'type' => $image['type'] ?? '',
      'width' => $image['width'] ?? '',
      'height' => $image['height'] ?? '',
      'alt' => $image['alt'] ?? '',
      'caption' => $image['caption'] ?? '',
      'description' => $image['description'] ?? '',
    ];

    foreach ($variants as $key => $variant) {
      $variants[$key] = [
        'width' => !empty($variant[0]) ? (int) $variant[0] : 0,
        'height' => !empty($variant[1]) ? (int) $variant[1] : 0,
        'media' => !empty($variant[2]) ? (int) $variant[2] : 0,
        'image_style' => !empty($variant[3]) ? $variant[3] : 'default',
      ];
    }

    // Sort array by media value (descending).
    usort($variants, fn(array $a, array $b): int => $b['media'] <=> $a['media']);

    $src = parse_url($default_image['src'], PHP_URL_PATH);
    if (str_starts_with($src, '/sites/default/files/')) {
      $image_uri = str_replace('/sites/default/files/', 'public://', $src);

      // Decode Czech characters in filename (e.g., Jel%C3%ADnek_web01.png).
      $image_uri = urldecode($image_uri);

      // Check if stage_file_proxy is enabled for local development.
      // @see https://www.drupal.org/project/stage_file_proxy/issues/2928564
      $stage_file_proxy_origin = $this->configFactory->get('stage_file_proxy.settings')->get('origin');
      $stage_file_proxy_enabled = !empty($stage_file_proxy_origin);

      if (file_exists($image_uri) || $stage_file_proxy_enabled) {
        // Get focal point hash once per image for cache busting.
        $focal_point_hash = $this->getFocalPointHash($image_uri);

        $factors = $this->getSrcsetFactors();

        foreach ($variants as $variant) {
          $file = $this->createVariantFile($variant, $image_uri, $default_image, $focal_point_hash);
          if (!$file['exists'] && !$stage_file_proxy_enabled) {
            continue;
          }

          $format = $this->getOutputFormat();
          $entry = [
            'src' => $file['src'],
            'type' => $format['mime'] ?? $default_image['type'],
            'width' => $file['width'],
            'height' => $file['height'],
            'media' => $variant['media'] > 0 ? '(min-width: ' . $variant['media'] . 'px)' : '',
          ];

          // A file that only the origin of Stage File Proxy has gets no list:
          // nothing says that the origin has the additional files too, and a
          // browser that picks a missing one shows a broken image.
          $srcset = $file['exists'] ? $this->buildSrcset($variant, $file, $factors, $image_uri, $default_image, $focal_point_hash) : [];
          if ($srcset !== []) {
            $entry['srcset'] = $srcset;
          }
          $result[] = $entry;
        }
      }
    }

    // Add original as fallback image.
    $result[] = $default_image;

    return $result;
  }

  /**
   * Create the derivative of one variant, unless it exists.
   *
   * @param array{width: int, height: int, media: int, image_style: string} $variant
   *   The variant configuration.
   * @param string $image_uri
   *   The URI of the source image.
   * @param array<string, mixed> $image
   *   The source image, read for width and height.
   * @param string $focal_point_hash
   *   The hash of the focal point, or an empty string.
   * @param list<int> $skip_widths
   *   Widths that need no file. Checked before the file is encoded.
   *
   * @return array{src: string, width: int|string|null, height: int|string|null, exists: bool}
   *   The URL and the size of the derivative, and whether the file is there.
   *   `exists` is FALSE for a skipped width.
   */
  private function createVariantFile(array $variant, string $image_uri, array $image, string $focal_point_hash, array $skip_widths = []): array {
    $image_style_id = $variant['width'] . '-' . $variant['height'] . '-' . $variant['image_style'];

    // Include focal point hash for crop styles to regenerate on change.
    if ($variant['image_style'] === 'crop' && $focal_point_hash !== '') {
      $image_style_id .= '-' . $focal_point_hash;
    }

    $image_style = ImageStyle::create(['name' => $image_style_id]);

    $this->addImageEffects($image_style, $variant);

    // Calculate dimensions after applying effects.
    $dimensions = [
      'width' => $image['width'],
      'height' => $image['height'],
    ];
    $image_style->transformDimensions($dimensions, $image_uri);

    $derivative_uri = $image_style->buildUri($image_uri);
    $skip = in_array((int) $dimensions['width'], $skip_widths, TRUE);

    return [
      'exists' => !$skip && (self::isFresh($derivative_uri, $image_uri) || $image_style->createDerivative($image_uri, $derivative_uri)),
      'src' => $image_style->buildUrl($image_uri),
      'width' => $dimensions['width'],
      'height' => $dimensions['height'],
    ];
  }

  /**
   * Whether a derivative exists and is not older than its source.
   *
   * Core deletes the derivatives of saved image styles when a file changes.
   * The styles of this class are never saved, so core does not know them, and
   * a source that is replaced under its own name would keep its old picture.
   *
   * A source time in the future does not count: each render would write the
   * file again until that time comes. A missing time does not count either,
   * which is also the case of a source that only Stage File Proxy can reach.
   */
  private static function isFresh(string $derivative_uri, string $image_uri): bool {
    if (!file_exists($derivative_uri)) {
      return FALSE;
    }
    $source_time = file_exists($image_uri) ? filemtime($image_uri) : FALSE;

    return $source_time === FALSE || $source_time > time() || filemtime($derivative_uri) >= $source_time;
  }

  /**
   * The usable factors of the `srcset` setting.
   *
   * Factor 1 is dropped: the file of the variant is always in the list. An
   * unusable value is dropped too, so a typo costs one size and not the page.
   *
   * @return list<float>
   *   Unique finite factors above 0. Empty means one file per variant.
   */
  private function getSrcsetFactors(): array {
    $factors = $this->configFactory->get(self::CONFIG_NAME)->get('srcset');
    $usable = [];
    foreach (is_array($factors) ? $factors : [] as $factor) {
      $factor = is_numeric($factor) ? (float) $factor : 0.0;
      if (is_finite($factor) && $factor > 0 && $factor !== 1.0 && !in_array($factor, $usable, TRUE)) {
        $usable[] = $factor;
      }
    }

    return $usable;
  }

  /**
   * The same cut at the other sizes, as a `srcset` list.
   *
   * No additional file enlarges its source: a factor above the source stops
   * at it. An unknown source size gives no list, because then nothing tells
   * an enlargement apart. `smart_crop` gives no list, because it looks for the
   * best region in the scaled pixels, so each size can show another region.
   *
   * @param array{width: int, height: int, media: int, image_style: string} $variant
   *   The variant configuration.
   * @param array{src: string, width: int|string|null, height: int|string|null, exists: bool} $own
   *   The file of the variant itself.
   * @param list<float> $factors
   *   The factors of the variant's size.
   * @param string $image_uri
   *   The URI of the source image.
   * @param array<string, mixed> $image
   *   The source image, read for width and height.
   * @param string $focal_point_hash
   *   The hash of the focal point, or an empty string.
   *
   * @return list<array{src: string, width: int}>
   *   The files by width, ascending, the own file included. Empty when there
   *   is no additional file.
   */
  private function buildSrcset(array $variant, array $own, array $factors, string $image_uri, array $image, string $focal_point_hash): array {
    $source_width = (int) $image['width'];
    $source_height = (int) $image['height'];
    if ($factors === [] || $source_width <= 0 || $source_height <= 0 || (int) $own['width'] <= 0 || $variant['image_style'] === 'smart_crop') {
      return [];
    }

    $ratios = [];
    if ($variant['width'] > 0) {
      $ratios[] = $source_width / $variant['width'];
    }
    if ($variant['height'] > 0) {
      $ratios[] = $source_height / $variant['height'];
    }
    if ($ratios === []) {
      return [];
    }
    // A crop fills its box, so the first side of the source that runs out is
    // the limit. The other styles fit the image into the box, so the side that
    // decides the scale is the limit.
    $limit = $variant['image_style'] === 'crop' ? min($ratios) : max($ratios);

    $files = [(int) $own['width'] => $own['src']];
    foreach ($factors as $factor) {
      $factor = min($factor, $limit);
      $size = $variant;
      foreach (['width', 'height'] as $side) {
        if ($variant[$side] > 0) {
          $size[$side] = max(1, (int) round($variant[$side] * $factor));
        }
      }

      $file = $this->createVariantFile($size, $image_uri, $image, $focal_point_hash, [0, ...array_keys($files)]);
      if ($file['exists']) {
        $files[(int) $file['width']] = $file['src'];
      }
    }
    if (count($files) === 1) {
      return [];
    }

    ksort($files);
    $srcset = [];
    foreach ($files as $width => $src) {
      $srcset[] = ['src' => $src, 'width' => $width];
    }

    return $srcset;
  }

  /**
   * Add image effects to an image style based on variant configuration.
   *
   * @param \Drupal\image\Entity\ImageStyle $image_style
   *   The image style entity to add effects to.
   * @param array{width: int, height: int, media: int, image_style: string} $variant
   *   The variant configuration.
   */
  private function addImageEffects(ImageStyle $image_style, array $variant): void {
    match ($variant['image_style']) {
      'crop' => $this->addCropEffect($image_style, $variant),
      'smart_crop' => self::addSmartCropEffect($image_style, $variant),
      'canvas' => self::addCanvasEffect($image_style, $variant),
      default => self::addScaleEffect($image_style, $variant),
    };

    // Fix image orientation by EXIF data.
    $image_style->addImageEffect([
      'id' => 'image_effects_auto_orient',
      'weight' => 2,
      'data' => ['scan_exif' => TRUE],
    ]);

    // Convert to modern format (AVIF preferred, WebP fallback).
    $format = $this->getOutputFormat();
    if ($format !== NULL) {
      $image_style->addImageEffect([
        'id' => 'image_convert',
        'weight' => 10,
        'data' => ['extension' => $format['extension']],
      ]);
    }
  }

  /**
   * Add crop effect using focal_point if available.
   */
  private function addCropEffect(ImageStyle $image_style, array $variant): void {
    if ($this->moduleHandler->moduleExists('focal_point')) {
      $image_style->addImageEffect([
        'id' => 'focal_point_scale_and_crop',
        'weight' => 1,
        'data' => [
          'width' => $variant['width'],
          'height' => $variant['height'],
          'crop_type' => 'focal_point',
        ],
      ]);
    }
    else {
      $image_style->addImageEffect([
        'id' => 'image_scale_and_crop',
        'weight' => 1,
        'data' => [
          'width' => $variant['width'],
          'height' => $variant['height'],
          'upscale' => TRUE,
          'anchor' => 'center-center',
        ],
      ]);
    }
  }

  /**
   * Add smart crop effect using entropy-based algorithm.
   */
  private static function addSmartCropEffect(ImageStyle $image_style, array $variant): void {
    $image_style->addImageEffect([
      'id' => 'image_effects_scale_and_smart_crop',
      'weight' => 1,
      'data' => [
        'width' => $variant['width'],
        'height' => $variant['height'],
        'upscale' => TRUE,
        'simulate' => FALSE,
        'algorithm' => 'entropy_slice',
      ],
    ]);
  }

  /**
   * Add canvas effect for exact dimensions with letterboxing.
   */
  private static function addCanvasEffect(ImageStyle $image_style, array $variant): void {
    $image_style->addImageEffect([
      'id' => 'image_scale',
      'weight' => 1,
      'data' => [
        'width' => $variant['width'],
        'height' => $variant['height'],
        'upscale' => TRUE,
      ],
    ]);

    $image_style->addImageEffect([
      'id' => 'image_effects_set_canvas',
      'weight' => 3,
      'data' => [
        'canvas_size' => 'exact',
        'canvas_color' => '',
        'exact' => [
          'width' => $variant['width'],
          'height' => $variant['height'],
          'placement' => 'center-center',
          'x_offset' => 0,
          'y_offset' => 0,
        ],
        'relative' => [
          'left' => 0,
          'right' => 0,
          'top' => 0,
          'bottom' => 0,
        ],
      ],
    ]);
  }

  /**
   * Add default scale effect.
   */
  private static function addScaleEffect(ImageStyle $image_style, array $variant): void {
    $image_style->addImageEffect([
      'id' => 'image_scale',
      'weight' => 1,
      'data' => [
        'width' => $variant['width'],
        'height' => $variant['height'],
      ],
    ]);
  }

  /**
   * Pick the variant tuples for this image.
   *
   * Two call shapes reach here. The historical one is a list of positional
   * tuples, which passes through untouched. The other is a single orientation
   * map:
   *
   * @code
   * {{ image|resizer({
   *   landscape: [['960', '720', '1280', 'crop'], ['480', '360', '', 'crop']],
   *   portrait:  [['720', '960', '1280', 'crop'], ['360', '480', '', 'crop']],
   *   square:    [['800', '800', '1280', 'crop'], ['400', '400', '', 'crop']],
   * }) }}
   * @endcode
   *
   * The map is recognised by shape: one argument, an array, carrying at
   * least one of landscape, portrait or square. Anything else is tuples,
   * so a caller that never writes a map never changes behaviour.
   *
   * @param array<int|string, mixed> $variants
   *   Positional tuples, or a one-element list holding an orientation map,
   *   or the orientation map itself for a direct PHP call.
   * @param array<string, mixed> $image
   *   The source image, read for width and height.
   *
   * @return array<int|string, mixed>
   *   The tuples to render.
   */
  private static function selectVariants(array $variants, array $image): array {
    $map = self::asOrientationMap($variants);
    if ($map === NULL) {
      return $variants;
    }

    $orientation = self::classifyAspect($image);
    // An absent or empty bucket falls through to landscape, so a map may
    // carry only the orientations that actually differ.
    $selected = $map[$orientation] ?? [];
    if (empty($selected)) {
      $selected = $map['landscape'] ?? [];
    }

    return is_array($selected) ? array_values($selected) : [];
  }

  /**
   * Read an orientation map out of the argument list, or NULL if there is none.
   *
   * @param array<int|string, mixed> $variants
   *   The arguments as they arrived.
   *
   * @return array<string, mixed>|null
   *   The map, or NULL when this is the positional-tuple shape.
   */
  private static function asOrientationMap(array $variants): ?array {
    // Through the Twig filter the map arrives wrapped by the variadic
    // collector; a direct PHP call passes it unwrapped.
    if (count($variants) === 1 && isset($variants[0]) && is_array($variants[0])) {
      $candidate = $variants[0];
    }
    else {
      $candidate = $variants;
    }

    // A bucket holds a LIST of tuples, so its first entry is itself an
    // array. A tuple that merely happens to be keyed by an orientation
    // name — ['landscape' => [100, 50, 900, 'default'], …], which the old
    // code accepted because it iterated every entry — has a scalar there,
    // and stays on the positional path.
    foreach (self::ORIENTATIONS as $orientation) {
      if (!isset($candidate[$orientation]) || !is_array($candidate[$orientation])) {
        continue;
      }
      $bucket = $candidate[$orientation];
      if ($bucket === [] || is_array(reset($bucket))) {
        return $candidate;
      }
    }

    return NULL;
  }

  /**
   * Classify an image as landscape, portrait or square.
   *
   * Dimensions come from the image array, never from the file.
   * MediaArrayBuilder fills them only when the file exists and is a valid
   * image, so a remote,
   * missing or broken file arrives with no dimensions at all. That is the
   * ordinary case for a stage_file_proxy site, not an edge case, and it lands
   * on landscape — the orientation a map is most likely to carry.
   *
   * @param array<string, mixed> $image
   *   The source image.
   *
   * @return string
   *   One of landscape, portrait or square.
   */
  private static function classifyAspect(array $image): string {
    // Float, not int. Media metadata is not always an integer, and casting
    // first moves an image across the band: 1000.9 x 900.1 is landscape by
    // its own numbers and square once both are truncated. A float also
    // survives a value larger than PHP_INT_MAX, where two very different
    // sides would otherwise both saturate and read as square.
    $width = (float) ($image['width'] ?? 0);
    $height = (float) ($image['height'] ?? 0);

    if ($width <= 0 || $height <= 0) {
      return 'landscape';
    }

    // Cross-multiplied so the band is computed without a division: the pair
    // is square while the difference stays inside the tolerance, measured
    // against the longer side so both edges of the band are inclusive.
    if (abs($width - $height) <= self::ASPECT_TOLERANCE * max($width, $height)) {
      return 'square';
    }

    return $width > $height ? 'landscape' : 'portrait';
  }

}
