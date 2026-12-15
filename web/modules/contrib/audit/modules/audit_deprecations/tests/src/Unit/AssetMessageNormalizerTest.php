<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_deprecations\Unit;

use Drupal\audit_deprecations\AssetMessageNormalizer;
use Drupal\audit_deprecations\DeprecationMessageParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for AssetMessageNormalizer.
 *
 * @coversDefaultClass \Drupal\audit_deprecations\AssetMessageNormalizer
 * @group audit
 */
#[Group('audit')]
class AssetMessageNormalizerTest extends UnitTestCase {

  protected const ROOT = '/var/www/html/app/app/web';

  protected const EXTENSION = 'modules/custom/foo';

  protected const ROUTE_MESSAGE = 'The _access_node_revision routing requirement is deprecated in drupal:9.3.0 and is removed from drupal:10.0.0. Use _entity_access instead. See https://www.drupal.org/node/3161210.';

  /**
   * Tests the four shapes of the reported path.
   *
   * @covers ::normalize
   * @dataProvider pathProvider
   */
  #[DataProvider('pathProvider')]
  public function testNormalizePath(string $file, int $line, string $expected_file, int $expected_line): void {
    $normalized = (new AssetMessageNormalizer())->normalize(self::ROUTE_MESSAGE, $file, $line, 'RouteDeprecationAnalyzer', self::ROOT, self::EXTENSION);

    $this->assertSame($expected_file, $normalized['file']);
    $this->assertSame($expected_line, $normalized['line']);
    $this->assertSame('RouteDeprecationAnalyzer', $normalized['identifier']);
  }

  /**
   * Provides reported paths with the expected file and line.
   *
   * @return array<string, array{0: string, 1: int, 2: string, 3: int}>
   *   The cases.
   */
  public static function pathProvider(): array {
    // phpcs:disable Drupal.Arrays.Array.LongLineDeclaration -- One row per case.
    return [
      'absolute under the root' => ['/var/www/html/app/app/web/modules/custom/foo/foo.routing.yml', 4, 'modules/custom/foo/foo.routing.yml', 4],
      'absolute outside the root' => ['/opt/core/templates/x.html.twig', 12, 'modules/custom/foo', 0],
      'absolute under the root but outside the extension' => ['/var/www/html/app/app/web/core/modules/system/templates/x.html.twig', 12, 'modules/custom/foo', 0],
      'already starting with the extension path' => ['modules/custom/foo/foo.libraries.yml', 0, 'modules/custom/foo/foo.libraries.yml', 0],
      'template name' => ['block--x.html.twig', 5, 'modules/custom/foo/block--x.html.twig', 5],
    ];
    // phpcs:enable Drupal.Arrays.Array.LongLineDeclaration
  }

  /**
   * Tests the Route message is a deprecation with its removal version.
   *
   * @covers ::normalize
   */
  public function testRouteMessageIsDeprecation(): void {
    $normalized = (new AssetMessageNormalizer())->normalize(self::ROUTE_MESSAGE, 'foo.routing.yml', 0, 'RouteDeprecationAnalyzer', self::ROOT, self::EXTENSION);
    $parsed = (new DeprecationMessageParser())->parse(self::ROUTE_MESSAGE, 11);

    $this->assertSame('ASSET_DEPRECATION', $normalized['code']);
    $this->assertSame('warning', $normalized['severity']);
    $this->assertSame('10.0.0', $parsed['removed_in']);
  }

  /**
   * Tests the notes of the analyzers are informational.
   *
   * @covers ::normalize
   * @dataProvider noteProvider
   */
  #[DataProvider('noteProvider')]
  public function testNotesAreInformational(string $message): void {
    $normalized = (new AssetMessageNormalizer())->normalize($message, 'foo.libraries.yml', 0, 'LibraryDeprecationAnalyzer', self::ROOT, self::EXTENSION);

    $this->assertSame('ASSET_DEPRECATION_NOTE', $normalized['code']);
    $this->assertSame('info', $normalized['severity']);
  }

  /**
   * Provides messages that are notes.
   *
   * @return array<string, array{0: string}>
   *   The cases.
   */
  public static function noteProvider(): array {
    return [
      'not installed' => ["The 'foo' extension is not installed. Cannot check deprecated library use."],
      'cannot decide' => ["The 'x' library (a dependency of 'y') is not defined because the defining extension is not installed. Cannot decide if it is deprecated or not."],
      'syntax error' => ['Twig template x.html.twig contains a syntax error and cannot be parsed.'],
    ];
  }

}
