<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Twig;

use Drupal\audit\Twig\AuditTwigExtension;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Twig\TwigFunction;

/**
 * Tests the score maths of AuditTwigExtension.
 *
 * Pure logic without services, so this is a Unit test.
 *
 * @group audit
 */
#[Group('audit')]
class AuditTwigExtensionTest extends UnitTestCase {

  /**
   * Tests the color state bands.
   *
   * @dataProvider colorStateProvider
   */
  #[DataProvider('colorStateProvider')]
  public function testScoreColorState(float $score, string $expected): void {
    $this->assertSame($expected, (new AuditTwigExtension())->scoreColorState($score));
  }

  /**
   * Data provider for testScoreColorState().
   *
   * @return array<string, array{float, string}>
   *   Score and expected state.
   */
  public static function colorStateProvider(): array {
    return [
      'below zero' => [-0.1, 'negative'],
      'zero' => [0.0, 'poor'],
      'top of poor' => [49.9, 'poor'],
      'bottom of average' => [50.0, 'average'],
      'top of average' => [89.9, 'average'],
      'bottom of good' => [90.0, 'good'],
      'perfect' => [100.0, 'good'],
    ];
  }

  /**
   * Tests the ring opacity ramp.
   *
   * @dataProvider opacityProvider
   */
  #[DataProvider('opacityProvider')]
  public function testScoreOpacity(float $score, float $expected): void {
    $this->assertSame($expected, (new AuditTwigExtension())->scoreOpacity($score));
  }

  /**
   * Data provider for testScoreOpacity().
   *
   * @return array<string, array{float, float}>
   *   Score and expected opacity.
   */
  public static function opacityProvider(): array {
    return [
      'negative is flat' => [-1.0, 1.0],
      'zero' => [0.0, 1.0],
      'poor middle' => [25.0, 0.72],
      'poor top' => [49.0, 0.45],
      'average bottom' => [50.0, 1.0],
      'average middle' => [70.0, 0.72],
      'average top' => [89.0, 0.45],
      'good bottom' => [90.0, 0.45],
      'good upper' => [96.0, 0.78],
      'perfect' => [100.0, 1.0],
    ];
  }

  /**
   * Tests that NULL, ints and numeric strings are normalized like a float.
   *
   * @param mixed $score
   *   The raw score as a template would pass it.
   * @param string $color
   *   The expected color state.
   * @param float $opacity
   *   The expected ring opacity.
   *
   * @dataProvider inputProvider
   */
  #[DataProvider('inputProvider')]
  public function testInputNormalization(mixed $score, string $color, float $opacity): void {
    $extension = new AuditTwigExtension();

    $this->assertSame($color, $extension->scoreColorState($score));
    $this->assertSame($opacity, $extension->scoreOpacity($score));
  }

  /**
   * Data provider for testInputNormalization().
   *
   * @return array<string, array{mixed, string, float}>
   *   Raw score, expected color and opacity.
   */
  public static function inputProvider(): array {
    return [
      'null' => [NULL, 'poor', 1.0],
      'int 96' => [96, 'good', 0.78],
      'string 96' => ['96', 'good', 0.78],
      'empty string' => ['', 'poor', 1.0],
    ];
  }

  /**
   * Tests the registered Twig function names.
   */
  public function testFunctionNames(): void {
    $this->assertSame(
      ['audit_score_color', 'audit_score_opacity'],
      array_map(
        static fn (TwigFunction $function): string => $function->getName(),
        (new AuditTwigExtension())->getFunctions()
      )
    );
  }

}
