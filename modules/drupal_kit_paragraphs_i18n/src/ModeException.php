<?php

declare(strict_types=1);

namespace Drupal\drupal_kit_paragraphs_i18n;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A switch of the mode that the model does not allow.
 */
final class ModeException extends \RuntimeException {

  public const NOT_SUPPORTED = 'not_supported';
  public const NO_TRANSLATION = 'no_translation';
  public const DEFAULT_LANGUAGE = 'default_language';
  public const UNKNOWN_MODE = 'unknown_mode';
  public const WRONG_SOURCE = 'wrong_source';
  public const TAKEN = 'taken';
  public const TYPE_NOT_ALLOWED = 'type_not_allowed';
  public const PENDING_DRAFT = 'pending_draft';

  public function __construct(
    public readonly string $reason,
    public readonly TranslatableMarkup $text,
  ) {
    parent::__construct(strip_tags((string) $text));
  }

}
