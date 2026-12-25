<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\fir_bookings\Exception\BookingException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * Talks to the VATSIM bookings API, member API and live data feed.
 */
final class VatsimClient {

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StateInterface $state,
    private readonly CacheBackendInterface $cache,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Whether an API key is available.
   */
  public function hasApiKey(): bool {
    return $this->apiKey() !== '';
  }

  /**
   * Creates a booking and returns its VATSIM ID.
   */
  public function createBooking(array $payload): int {
    [$code, $body] = $this->bookingRequest('POST', '/api/booking', ['json' => $payload]);
    if ($code !== 201 || empty($body['id'])) {
      throw $this->apiError('create', $code, $body);
    }
    return (int) $body['id'];
  }

  /**
   * Updates a booking.
   */
  public function updateBooking(int $external_id, array $payload): void {
    [$code, $body] = $this->bookingRequest('PUT', '/api/booking/' . $external_id, ['json' => $payload]);
    if ($code !== 200) {
      throw $this->apiError('update', $code, $body);
    }
  }

  /**
   * Deletes a booking.
   */
  public function deleteBooking(int $external_id, int $cid): void {
    [$code, $body] = $this->bookingRequest('DELETE', '/api/booking/' . $external_id, ['json' => ['cid' => $cid]]);
    if ($code !== 200 && $code !== 204) {
      throw $this->apiError('delete', $code, $body);
    }
  }

  /**
   * Lists the bookings of a subdivision.
   */
  public function listBookings(string $division, string $subdivision): array {
    [$code, $body] = $this->bookingRequest('GET', '/api/booking', [
      'query' => [
        'division' => $division,
        'subdivision' => $subdivision,
        'sort' => 'start',
        'sort_dir' => 'asc',
      ],
    ]);
    if ($code !== 200 || !is_array($body) || !array_is_list($body)) {
      throw $this->apiError('list', $code, $body);
    }
    return array_filter($body, 'is_array');
  }

  /**
   * Returns a member's division, subdivision and rating.
   */
  public function getMember(string $cid): array {
    [$code, $body] = $this->request('GET', $this->setting('member_api_base') . '/v2/members/' . $cid, [
      'headers' => ['X-API-Key' => $this->apiKey()],
      'timeout' => 10,
    ]);
    if ($code !== 200 || !isset($body['id'])) {
      throw $this->apiError('member lookup', $code, $body);
    }
    return $body;
  }

  /**
   * Returns controllers online now, or NULL if the feed is unavailable.
   *
   * VATSIM refreshes the feed every 15 seconds, so it is cached for as long.
   */
  public function getOnlineControllers(): ?array {
    if ($cached = $this->cache->get('fir_bookings:online')) {
      return $cached->data;
    }
    $online = NULL;
    try {
      [$code, $body] = $this->request('GET', $this->setting('data_feed_url'), ['timeout' => 10]);
      if ($code === 200 && isset($body['controllers']) && is_array($body['controllers'])) {
        $online = array_map(fn(array $controller): array => [
          'cid' => (string) ($controller['cid'] ?? ''),
          'callsign' => (string) ($controller['callsign'] ?? ''),
          'logon' => (int) strtotime((string) ($controller['logon_time'] ?? '')),
        ], $body['controllers']);
      }
    }
    catch (BookingException) {
      // Already logged. An unavailable feed gives an "unknown" status.
    }
    $this->cache->set('fir_bookings:online', $online, $this->time->getCurrentTime() + 15);
    return $online;
  }

  /**
   * Sends an authenticated request to the bookings API.
   */
  private function bookingRequest(string $method, string $path, array $options): array {
    if (!$this->hasApiKey()) {
      throw new BookingException('The VATSIM API key has not been configured.');
    }
    return $this->request($method, $this->setting('api_base') . $path, $options + [
      'headers' => ['Authorization' => 'Bearer ' . $this->apiKey()],
      'timeout' => 15,
    ]);
  }

  /**
   * Sends a request and returns the status code and decoded body.
   */
  private function request(string $method, string $url, array $options): array {
    $options['headers']['Accept'] = 'application/json';
    try {
      $response = $this->httpClient->request($method, $url, $options + ['http_errors' => FALSE]);
      return [$response->getStatusCode(), json_decode((string) $response->getBody(), TRUE)];
    }
    catch (GuzzleException $e) {
      $this->logger->error('VATSIM request @method @url failed: @message', [
        '@method' => $method,
        '@url' => $url,
        '@message' => $e->getMessage(),
      ]);
      throw new BookingException('Failed to reach the VATSIM API. Please try again later.', 0, $e);
    }
  }

  /**
   * Logs an unexpected response and builds the matching exception.
   */
  private function apiError(string $operation, int $code, mixed $body): BookingException {
    $message = is_array($body) && is_string($body['message'] ?? NULL) ? $body['message'] : '';
    $this->logger->error('VATSIM @operation returned HTTP @code: @message', [
      '@operation' => $operation,
      '@code' => $code,
      '@message' => $message ?: 'no message',
    ]);
    return new BookingException($message !== '' ? 'VATSIM: ' . $message : "The VATSIM API returned an unexpected response ($code).");
  }

  /**
   * Returns the API key; settings.php takes priority over the settings form.
   */
  private function apiKey(): string {
    return (string) (Settings::get('fir_bookings_api_key') ?: $this->state->get('fir_bookings.api_key', ''));
  }

  /**
   * Returns a URL setting without a trailing slash.
   */
  private function setting(string $name): string {
    return rtrim((string) $this->configFactory->get('fir_bookings.settings')->get($name), '/');
  }

}
