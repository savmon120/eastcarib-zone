<?php

namespace Drupal\viewsreference\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a views reference setting attribute object.
 *
 * @see \Drupal\viewsreference\Plugin\ViewsReferenceSettingManager
 * @see plugin_api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class ViewsReferenceSetting extends Plugin {

  /**
   * Constructs a ViewsReferenceSetting attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The label of the plugin.
   * @param mixed $default_value
   *   The field default value.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly mixed $default_value = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}
