<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_deprecations\Unit;

use Drupal\audit_deprecations\DeprecationMessageParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for DeprecationMessageParser.
 *
 * The parser is pure PHP, so this is a Unit test without mocks. The messages
 * are the real PHPStan output, with its line breaks and double spaces.
 *
 * @coversDefaultClass \Drupal\audit_deprecations\DeprecationMessageParser
 * @group audit
 */
#[Group('audit')]
class DeprecationMessageParserTest extends UnitTestCase {

  protected const HIDE = "Call to deprecated function hide():\nin drupal:11.4.0 and is removed from drupal:13.0.0. To hide form\n  elements, use ['#access'] = FALSE. For render elements, use\n  ['#printed'] = TRUE.";

  protected const PREPROCESS = "Call to deprecated function template_preprocess_select():\nin drupal:11.3.0 and is removed from drupal:12.0.0. Initial\n  template_preprocess functions are registered directly in hook_theme().";

  /**
   * Tests the code, severity and versions of a message.
   *
   * @covers ::parse
   * @dataProvider messageProvider
   */
  #[DataProvider('messageProvider')]
  public function testParse(string $message, int $core_major, string $code, string $severity, ?string $project, ?string $deprecated_in, ?string $removed_in): void {
    $parsed = (new DeprecationMessageParser())->parse($message, $core_major);

    $this->assertSame($code, $parsed['code']);
    $this->assertSame($severity, $parsed['severity']);
    $this->assertSame($project, $parsed['project']);
    $this->assertSame($deprecated_in, $parsed['deprecated_in']);
    $this->assertSame($removed_in, $parsed['removed_in']);
  }

  /**
   * Provides messages with their expected parse.
   *
   * @return array<string, array{0: string, 1: int, 2: string, 3: string, 4: string|null, 5: string|null, 6: string|null}>
   *   The cases.
   */
  public static function messageProvider(): array {
    if (!defined('AUDIT_TEST_USER_CONSTANT')) {
      define('AUDIT_TEST_USER_CONSTANT', 1);
    }
    // phpcs:disable Drupal.Arrays.Array.LongLineDeclaration -- One row per case.
    return [
      'drupal function removed in two majors' => [self::HIDE, 11, 'DRUPAL_DEPRECATION', 'warning', 'drupal', '11.4.0', '13.0.0'],
      'drupal function removed in the next major' => [self::PREPROCESS, 11, 'DRUPAL_DEPRECATION', 'error', 'drupal', '11.3.0', '12.0.0'],
      'same message on core 10' => [self::PREPROCESS, 10, 'DRUPAL_DEPRECATION', 'warning', 'drupal', '11.3.0', '12.0.0'],
      'php function utf8_encode' => ['Call to deprecated function utf8_encode().', 11, 'PHP_DEPRECATION', 'warning', NULL, NULL, NULL],
      'php function strftime' => ['Call to deprecated function strftime().', 11, 'PHP_DEPRECATION', 'warning', NULL, NULL, NULL],
      'function that is not defined' => ['Call to deprecated function my_custom_fn().', 11, 'LIBRARY_DEPRECATION', 'warning', NULL, NULL, NULL],
      'contrib project' => ['Call to deprecated function webform_foo(): in webform:6.2.0 and is removed from webform:7.0.0. Use X.', 11, 'LIBRARY_DEPRECATION', 'warning', 'webform', '6.2.0', '7.0.0'],
      'php constant' => ['Use of constant FILTER_SANITIZE_STRING is deprecated.', 11, 'PHP_DEPRECATION', 'warning', NULL, NULL, NULL],
      'user constant' => ['Use of constant AUDIT_TEST_USER_CONSTANT is deprecated.', 11, 'LIBRARY_DEPRECATION', 'warning', NULL, NULL, NULL],
      'method of a php class' => ['Call to deprecated method foo() of class DateTime.', 11, 'PHP_DEPRECATION', 'warning', NULL, NULL, NULL],
    ];
    // phpcs:enable Drupal.Arrays.Array.LongLineDeclaration
  }

  /**
   * Tests the replacement text is whitespace-normalized, or NULL.
   *
   * @covers ::parse
   */
  public function testReplacement(): void {
    $parser = new DeprecationMessageParser();

    $this->assertSame(
      "To hide form elements, use ['#access'] = FALSE. For render elements, use ['#printed'] = TRUE.",
      $parser->parse(self::HIDE, 11)['replacement']
    );
    $this->assertNull($parser->parse('Call to deprecated function utf8_encode().', 11)['replacement']);
  }

  /**
   * Tests the symbol of functions and of class members.
   *
   * @covers ::parse
   */
  public function testSymbol(): void {
    $parser = new DeprecationMessageParser();

    $this->assertSame('hide', $parser->parse(self::HIDE, 11)['symbol']);
    $this->assertSame('DateTime::foo', $parser->parse('Call to deprecated method foo() of class DateTime.', 11)['symbol']);
    $this->assertNull($parser->parse('Something else is deprecated.', 11)['symbol']);
    $this->assertSame('FILTER_SANITIZE_STRING', $parser->parse('Use of constant FILTER_SANITIZE_STRING is deprecated.', 11)['symbol']);
  }

  /**
   * Tests a class that is not loaded is neither autoloaded nor internal.
   *
   * @covers ::isPhpInternal
   * @covers ::parse
   */
  public function testNotLoadedClassIsNeverAutoloaded(): void {
    $name = 'Vendor\\Audit\\NeverLoadedClass';
    $requested = [];
    $spy = static function (string $class) use (&$requested): void {
      $requested[] = $class;
    };
    spl_autoload_register($spy);
    try {
      $parsed = (new DeprecationMessageParser())->parse('Instantiation of deprecated class ' . $name . '.', 11);
    }
    finally {
      spl_autoload_unregister($spy);
    }

    $this->assertSame('LIBRARY_DEPRECATION', $parsed['code']);
    $this->assertSame($name, $parsed['symbol']);
    $this->assertNotContains($name, $requested);
    $this->assertFalse(class_exists($name, FALSE));
  }

}
