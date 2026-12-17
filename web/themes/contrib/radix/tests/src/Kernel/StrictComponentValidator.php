<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Kernel;

use Drupal\Core\Plugin\Component;
use Drupal\Core\Render\Component\Exception\InvalidComponentException;
use Drupal\Core\Render\Element;
use Drupal\Core\Theme\Component\ComponentValidator;
use JsonSchema\Validator;

/**
 * Validates component props like Drupal core 11.5 and later does.
 *
 * Before Drupal 11.5, core implicitly added the "object" type to every prop,
 * so a keyed array passed to a prop declared as "array" or "string" was
 * accepted. Since 11.5 it fails validation. This validator rejects such
 * values on every core version, so the tests catch these schema errors on
 * older core versions, too.
 *
 * @see https://www.drupal.org/node/3554720
 */
class StrictComponentValidator extends ComponentValidator {

  /**
   * The prop types that are JSON Schema types (and not class names).
   */
  private const JSON_SCHEMA_TYPES = [
    'array',
    'boolean',
    'integer',
    'null',
    'number',
    'object',
    'string',
  ];

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $context
   */
  public function validateProps(array $context, Component $component): bool {
    parent::validateProps($context, $component);

    $errors = [];
    $properties = $component->getPluginDefinition()['props']['properties'] ?? [];
    foreach ($properties as $name => $definition) {
      if (!isset($context[$name]) || !isset($definition['type'])) {
        continue;
      }
      $types = (array) $definition['type'];
      // Props allowing objects or class instances are fully validated by core.
      if (in_array('object', $types, TRUE) || array_diff($types, self::JSON_SCHEMA_TYPES)) {
        continue;
      }
      // Core accepts render arrays for any prop type.
      if (is_array($context[$name]) && Element::isRenderArray($context[$name])) {
        continue;
      }
      // Encodes the value like core does before validating it.
      $value = Validator::arrayToObjectRecursive([$name => $context[$name]])->{$name};
      if (is_object($value)) {
        $errors[] = sprintf('[%s/%s] Object value found, but a type of [%s] is required.', $component->getPluginId(), $name, implode(', ', $types));
      }
    }
    if (!empty($errors)) {
      throw new InvalidComponentException(implode("\n", $errors));
    }
    return TRUE;
  }

}
