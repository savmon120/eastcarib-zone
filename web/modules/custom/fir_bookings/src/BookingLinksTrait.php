<?php

declare(strict_types=1);

namespace Drupal\fir_bookings;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Url;

/**
 * Builds links that open a booking form in a dialog.
 */
trait BookingLinksTrait {

  /**
   * Returns a link array for "operations" or "link" elements.
   */
  protected function dialogLink(string|\Stringable $title, string $route, array $parameters, ?string $return_route = NULL, array $return_query = []): array {
    $options = $return_route ? ['query' => ['destination' => Url::fromRoute($return_route, [], ['query' => $return_query])->toString()]] : [];
    return [
      'title' => $title,
      'url' => Url::fromRoute($route, $parameters, $options),
      'attributes' => [
        'class' => ['use-ajax'],
        'data-dialog-type' => 'modal',
        'data-dialog-options' => Json::encode(['width' => 640, 'classes' => ['ui-dialog' => 'fir-dialog']]),
      ],
    ];
  }

  /**
   * Returns the Edit and Cancel links of a booking.
   *
   * @param object $booking
   * @param string $return_route
   * @param array $return_query
   */
  protected function bookingLinks(object $booking, string $return_route, array $return_query = []): array {
    return [
      'edit' => $this->dialogLink($this->t('Edit'), 'fir_bookings.edit', ['booking_id' => $booking->id], $return_route, $return_query),
      'cancel' => $this->dialogLink($this->t('Cancel'), 'fir_bookings.cancel', ['booking_id' => $booking->id], $return_route, $return_query),
    ];
  }

}
