<?php

namespace Drupal\ecz_vatsim\Controller;

use Drupal\Core\Controller\ControllerBase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Serves member statistics from the VATSIM API.
 *
 * VATSIM allows the whole site only a few requests a minute, so each member's
 * numbers are kept for a while, and the last known ones are shown when VATSIM
 * can't be asked.
 */
class VatsimStatsController extends ControllerBase {

  /**
   * How long a member's numbers count as fresh, in seconds.
   */
  const FRESH = 900;

  /**
   * How long they are kept as a fallback, in seconds.
   */
  const KEEP = 604800;

  /**
   * Cache ID holding the time before which VATSIM must not be asked again.
   */
  const RETRY_CID = 'ecz_vatsim:stats_retry_at';

  protected $client;

  public function __construct() {
    $this->client = new Client([
      'timeout' => 10,
    ]);
  }

  /**
   * Returns a member's total hours.
   */
  public function getStats($cid) {
    return $this->respond("stats:$cid", "https://api.vatsim.net/v2/members/$cid/stats", function (array $stats) use ($cid) {
      return [
        'cid' => $cid,
        'atc_hours_total' => $stats['atc'] ?? 0,
        'pilot_hours_total' => $stats['pilot'] ?? 0,
        'ratings' => [
          's1' => $stats['s1'] ?? 0,
          's2' => $stats['s2'] ?? 0,
          's3' => $stats['s3'] ?? 0,
          'c1' => $stats['c1'] ?? 0,
          'c2' => $stats['c2'] ?? 0,
          'c3' => $stats['c3'] ?? 0,
        ],
      ];
    });
  }

  /**
   * Returns a summary of a member's recent controlling sessions.
   */
  public function getAtc($cid) {
    return $this->respond("atc:$cid", "https://api.vatsim.net/v2/members/$cid/atc", [$this, 'summarizeSessions']);
  }

  /**
   * Sums up the sessions VATSIM returns.
   */
  protected function summarizeSessions(array $data): array {
    $thirtyDaysAgo = new \DateTime('-30 days');
    $weekAgo = new \DateTime('-7 days');

    $totalMinutes30d = 0;
    $sessionsThisWeek = 0;
    $positionCounts = [];

    // VATSIM wraps ATC sessions inside "items".
    foreach ($data['items'] ?? [] as $session) {
      $conn = is_array($session) ? ($session['connection_id'] ?? NULL) : NULL;
      if (empty($conn['start']) || empty($conn['end'])) {
        continue;
      }

      $start = new \DateTime($conn['start']);
      $end = new \DateTime($conn['end']);

      if ($start >= $thirtyDaysAgo) {
        $totalMinutes30d += ($end->getTimestamp() - $start->getTimestamp()) / 60;
      }
      if ($start >= $weekAgo) {
        $sessionsThisWeek++;
      }
      if (!empty($conn['callsign'])) {
        $positionCounts[$conn['callsign']] = ($positionCounts[$conn['callsign']] ?? 0) + 1;
      }
    }

    arsort($positionCounts);

    return [
      'hours_30d' => round($totalMinutes30d / 60, 2),
      'sessions_week' => $sessionsThisWeek,
      'top_position' => array_key_first($positionCounts),
    ];
  }

  /**
   * Answers from the cache when fresh, else from VATSIM, else with old numbers.
   */
  protected function respond(string $key, string $url, callable $summarize): JsonResponse {
    $cache = $this->cache();
    $cache_id = "ecz_vatsim:member:$key";
    $now = \Drupal::time()->getRequestTime();

    $saved = $cache->get($cache_id);
    if ($saved && $saved->data['fetched'] > $now - self::FRESH) {
      return new JsonResponse($saved->data['payload']);
    }

    if (!$cache->get(self::RETRY_CID)) {
      try {
        $data = json_decode((string) $this->client->get($url)->getBody(), TRUE);
        if (!is_array($data)) {
          throw new \UnexpectedValueException('VATSIM returned no usable data.');
        }
        $payload = $summarize($data);
        $cache->set($cache_id, ['fetched' => $now, 'payload' => $payload], $now + self::KEEP);
        return new JsonResponse($payload);
      }
      catch (\Exception $e) {
        $response = $e instanceof RequestException ? $e->getResponse() : NULL;
        if ($e instanceof ConnectException || ($response && $response->getStatusCode() === 429)) {
          $wait = $response ? (int) $response->getHeaderLine('Retry-After') : 0;
          $wait = min(max($wait, 30), 300);
          $cache->set(self::RETRY_CID, TRUE, $now + $wait);
        }
        $this->getLogger('ecz_vatsim')->warning('Member statistics unavailable: @message', ['@message' => $e->getMessage()]);
      }
    }

    if ($saved) {
      return new JsonResponse($saved->data['payload']);
    }
    return new JsonResponse(['error' => 'VATSIM statistics are unavailable right now.'], 503);
  }

}
