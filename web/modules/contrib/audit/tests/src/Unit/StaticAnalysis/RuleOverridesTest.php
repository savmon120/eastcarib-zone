<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\StaticAnalysis;

use Drupal\Tests\UnitTestCase;
use Drupal\audit\StaticAnalysis\RuleOverrides;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the audit.settings:rule_overrides parser and matcher.
 *
 * @group audit
 */
#[CoversClass(RuleOverrides::class)]
#[Group('audit')]
class RuleOverridesTest extends UnitTestCase {

  /**
   * Tests that an empty setting keeps the rule severity.
   */
  public function testNoOverrides(): void {
    $overrides = RuleOverrides::fromString('');
    $this->assertSame('error', $overrides->apply('DEBUG_DPM', 'web/modules/custom/foo/foo.module', 'error'));
  }

  /**
   * Tests a site-wide override, matched case-insensitively.
   */
  public function testSiteWideOverride(): void {
    $overrides = RuleOverrides::fromString("t_function_xss disabled\nDEBUG_DPM Warning");
    $this->assertNull($overrides->apply('T_FUNCTION_XSS', 'web/modules/custom/foo/foo.module', 'warning'));
    $this->assertSame('warning', $overrides->apply('DEBUG_DPM', 'web/modules/custom/foo/foo.module', 'error'));
  }

  /**
   * Tests that a path pattern limits the override to the matching files.
   */
  public function testPathOverride(): void {
    $overrides = RuleOverrides::fromString('CACHE_MAX_AGE_ZERO */src/Controller/Admin* notice');
    $this->assertSame('notice', $overrides->apply('CACHE_MAX_AGE_ZERO', 'web/modules/custom/foo/src/Controller/AdminReportController.php', 'error'));
    $this->assertSame('error', $overrides->apply('CACHE_MAX_AGE_ZERO', 'web/modules/custom/foo/src/Controller/PageController.php', 'error'));
  }

  /**
   * Tests that "?" matches one character and other characters are literal.
   */
  public function testPatternCharacters(): void {
    $overrides = RuleOverrides::fromString("DEBUG_DPM web/modules/custom/foo/foo.module disabled\nDEBUG_KINT web/modules/custom/v?/* disabled");
    $this->assertNull($overrides->apply('DEBUG_DPM', 'web/modules/custom/foo/foo.module', 'error'));
    $this->assertSame('error', $overrides->apply('DEBUG_DPM', 'web/modules/custom/foo/fooXmodule', 'error'));
    $this->assertNull($overrides->apply('DEBUG_KINT', 'web/modules/custom/v2/v2.module', 'error'));
    $this->assertSame('error', $overrides->apply('DEBUG_KINT', 'web/modules/custom/v10/v10.module', 'error'));
  }

  /**
   * Tests that the last matching override wins.
   */
  public function testLastMatchWins(): void {
    $overrides = RuleOverrides::fromString("DIRECT_DB_CONNECTION disabled\nDIRECT_DB_CONNECTION web/modules/custom/api/* error");
    $this->assertNull($overrides->apply('DIRECT_DB_CONNECTION', 'web/modules/custom/migrate_tools/src/Batch.php', 'warning'));
    $this->assertSame('error', $overrides->apply('DIRECT_DB_CONNECTION', 'web/modules/custom/api/src/Client.php', 'warning'));
  }

  /**
   * Tests that comments, empty lines and invalid lines are skipped.
   */
  public function testInvalidLines(): void {
    $raw = "# Team policy\n\nQUERY_NO_RANGE disabled\nQUERY_NO_RANGE\nDEBUG_DPM path info\nBAD-ID disabled\nA B C notice";
    $this->assertSame(['QUERY_NO_RANGE', 'DEBUG_DPM path info', 'BAD-ID disabled', 'A B C notice'], RuleOverrides::invalidLines($raw));
    $this->assertNull(RuleOverrides::fromString($raw)->apply('QUERY_NO_RANGE', 'web/modules/custom/foo/foo.module', 'warning'));
  }

}
