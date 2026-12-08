<?php

namespace Drupal\viewsreference\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the ViewsReferenceDisplayIdConstraint constraint.
 *
 * @internal
 */
class ViewsReferenceDisplayIdConstraintValidator extends ConstraintValidator {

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
    }
  }

}
