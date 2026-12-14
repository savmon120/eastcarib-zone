<?php

namespace Drupal\viewsreference\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\viewsreference\Plugin\Field\FieldType\ViewsReferenceItem;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the ViewsReferenceDisplayIdConstraint constraint.
 *
 * @internal
 */
class ViewsReferenceDisplayIdConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(protected EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    /** @phpstan-ignore-next-line */
    return new static($container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!isset($value)) {
      return;
    }
    if (empty($value)) {
      $this->context->buildViolation($constraint->message)
        ->setInvalidValue($value)
        ->addViolation();
      return;
    }

    $item = $this->context->getObject()?->getParent();
    if (!$item instanceof ViewsReferenceItem || !is_string($item->target_id) || $item->target_id === '') {
      return;
    }
    $view_id = $item->target_id;
    $view = $this->entityTypeManager->getStorage('view')->load($view_id);
    // A missing view is reported by the reference constraint.
    if (!$view) {
      return;
    }

    $settings = $item->getFieldDefinition()->getSettings();

    // Older configs may still store unchecked views as 0.
    $preselect_views = array_filter($settings['preselect_views'] ?? []);
    if ($preselect_views && !isset($preselect_views[$view_id]) && !in_array($view_id, $preselect_views, TRUE)) {
      $this->context->buildViolation($constraint->viewNotAllowedMessage, ['%view' => $view_id])
        ->setInvalidValue($value)
        ->addViolation();
      return;
    }

    $display = $view->get('display')[$value] ?? NULL;
    // If the key doesn't exist, enabled is assumed.
    if (!$display || !($display['display_options']['enabled'] ?? TRUE)) {
      $this->context->buildViolation($constraint->displayNotFoundMessage, [
        '%display' => $value,
        '%view' => $view_id,
      ])
        ->setInvalidValue($value)
        ->addViolation();
      return;
    }

    $plugin_types = array_filter($settings['plugin_types'] ?? []);
    if (!in_array($display['display_plugin'], $plugin_types, TRUE)) {
      $this->context->buildViolation($constraint->displayTypeNotAllowedMessage, [
        '%display' => $value,
        '%view' => $view_id,
      ])
        ->setInvalidValue($value)
        ->addViolation();
    }
  }

}
