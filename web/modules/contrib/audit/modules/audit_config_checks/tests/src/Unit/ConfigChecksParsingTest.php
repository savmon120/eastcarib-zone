<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_config_checks\Unit;

use Drupal\audit_config_checks\Plugin\AuditAnalyzer\ConfigChecksAnalyzer;
use Drupal\audit_config_checks\Service\ConfigChecksRunner;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the text representation of the configured expectations.
 *
 * The settings page edits the lists as text and stores them structured, so
 * both directions of that conversion are exercised here.
 *
 * @group audit
 * @coversDefaultClass \Drupal\audit_config_checks\Service\ConfigChecksRunner
 */
#[Group('audit')]
class ConfigChecksParsingTest extends UnitTestCase {

  /**
   * Tests that blank lines and comments are dropped, keeping line numbers.
   */
  public function testSplitLinesKeepsOriginalLineNumbers(): void {
    $input = "# a comment\n\nsystem.logging:error_level = hide\n   \ndevel";

    $this->assertSame(
      [3 => 'system.logging:error_level = hide', 5 => 'devel'],
      ConfigChecksRunner::splitLines($input),
    );
  }

  /**
   * Tests that well formed lines become structured configuration.
   */
  public function testParseExpectations(): void {
    $input = "system.logging:error_level = hide\n"
      . "system.performance : css.preprocess = true\n"
      . "# ignored\n"
      . "not an expectation\n"
      . "views.view.frontpage:display.default.display_options.cache.type = tag";

    $this->assertSame([
      ['config' => 'system.logging', 'key' => 'error_level', 'operator' => '=', 'value' => 'hide'],
      ['config' => 'system.performance', 'key' => 'css.preprocess', 'operator' => '=', 'value' => 'true'],
      [
        'config' => 'views.view.frontpage',
        'key' => 'display.default.display_options.cache.type',
        'operator' => '=',
        'value' => 'tag',
      ],
    ], ConfigChecksRunner::parseExpectations($input));
  }

  /**
   * Tests that a stored list is rendered back as editable text.
   */
  public function testFormatExpectations(): void {
    $stored = [
      ['config' => 'system.logging', 'key' => 'error_level', 'operator' => '=', 'value' => 'hide'],
      ['config' => 'system.performance', 'key' => 'css.preprocess', 'operator' => '=', 'value' => 'true'],
    ];

    $this->assertSame(
      "system.logging:error_level = hide\nsystem.performance:css.preprocess = true",
      ConfigChecksAnalyzer::formatExpectations($stored),
    );
  }

  /**
   * Tests the negated form, for keys where any value but one is acceptable.
   */
  public function testParseNegatedExpectation(): void {
    $input = "system.performance:cache.page.max_age != 0\nsystem.logging:error_level = hide";

    $parsed = ConfigChecksRunner::parseExpectations($input);

    $this->assertSame([
      [
        'config' => 'system.performance',
        'key' => 'cache.page.max_age',
        'operator' => '!=',
        'value' => '0',
      ],
      ['config' => 'system.logging', 'key' => 'error_level', 'operator' => '=', 'value' => 'hide'],
    ], $parsed);
    $this->assertSame($input, ConfigChecksAnalyzer::formatExpectations($parsed));
  }

  /**
   * Tests that an expectation stored without an operator reads as equality.
   */
  public function testStoredExpectationWithoutOperatorFormatsAsEquality(): void {
    $stored = [['config' => 'system.logging', 'key' => 'error_level', 'value' => 'hide']];

    $this->assertSame(
      'system.logging:error_level = hide',
      ConfigChecksAnalyzer::formatExpectations($stored),
    );
  }

  /**
   * Tests that text survives a round trip through configuration.
   */
  public function testExpectationsRoundTrip(): void {
    $text = "system.logging:error_level = hide\nsystem.performance:cache.page.max_age != 0";

    $this->assertSame(
      $text,
      ConfigChecksAnalyzer::formatExpectations(ConfigChecksRunner::parseExpectations($text)),
    );
  }

  /**
   * Tests that absent or malformed stored values render as empty text.
   *
   * @dataProvider providerEmptyStoredValues
   */
  #[DataProvider('providerEmptyStoredValues')]
  public function testFormattingHandlesAbsentConfiguration(mixed $stored): void {
    $this->assertSame('', ConfigChecksAnalyzer::formatExpectations($stored));
    $this->assertSame('', ConfigChecksAnalyzer::formatModules($stored));
  }

  /**
   * Data provider for testFormattingHandlesAbsentConfiguration().
   *
   * @return array<string, array{mixed}>
   *   Values a freshly installed or hand-edited configuration can hold.
   */
  public static function providerEmptyStoredValues(): array {
    return [
      'never set' => [NULL],
      'empty list' => [[]],
      'wrong type' => ['not a list'],
    ];
  }

  /**
   * Tests that a stored module list is rendered one per line.
   */
  public function testFormatModules(): void {
    $this->assertSame("devel\nwebprofiler", ConfigChecksAnalyzer::formatModules(['devel', 'webprofiler']));
  }

}
