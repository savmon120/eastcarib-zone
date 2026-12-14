<?php

namespace Drupal\viewsreference\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks the display ID is set and allowed by the field settings.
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

  /**
   * The message when the view is not one of the preselected views.
   *
   * @var string
   */
  public $viewNotAllowedMessage = 'The view %view is not allowed in this field.';

  /**
   * The message when the display does not exist on the view or is disabled.
   *
   * @var string
   */
  public $displayNotFoundMessage = 'The display %display is not available on the view %view.';

  /**
   * The message when the display's plugin type is not allowed.
   *
   * @var string
   */
  public $displayTypeNotAllowedMessage = 'The display %display of the view %view is of a type that is not allowed in this field.';

}
