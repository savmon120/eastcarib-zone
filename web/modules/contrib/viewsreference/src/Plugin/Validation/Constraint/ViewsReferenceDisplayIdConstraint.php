<?php

namespace Drupal\viewsreference\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks if the display id is set.
 *
 * @internal
 */
#[Constraint(
  id: 'ViewsReferenceDisplayId',
  label: new TranslatableMarkup('Views Reference Display Id', options: ['context' => 'Validation']),
)]
class ViewsReferenceDisplayIdConstraint extends SymfonyConstraint {

  /**
   * This message will appear if the display_id is empty.
   *
   * @var string
   */
  public $message = 'Views Reference Display ID is required.';

}
