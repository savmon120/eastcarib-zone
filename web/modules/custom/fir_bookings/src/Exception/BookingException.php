<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Exception;

/**
 * A booking failure whose message is safe to show to the user.
 */
final class BookingException extends \RuntimeException {}
