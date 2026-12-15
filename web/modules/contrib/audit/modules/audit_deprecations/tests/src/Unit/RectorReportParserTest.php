<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_deprecations\Unit;

use Drupal\audit_deprecations\RectorReportParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for RectorReportParser.
 *
 * @coversDefaultClass \Drupal\audit_deprecations\RectorReportParser
 * @group audit
 */
#[Group('audit')]
class RectorReportParserTest extends UnitTestCase {

  /**
   * Tests the real Rector report of the fixture module.
   *
   * @covers ::parse
   */
  public function testParseRealReport(): void {
    $json = (string) file_get_contents(__DIR__ . '/../../fixtures/rector-report.json');

    $report = (new RectorReportParser())->parse($json);

    $this->assertNotNull($report);
    $this->assertSame(0, $report['errors']);
    $this->assertCount(1, $report['files']);
    $file = $report['files'][0];
    $this->assertSame('web/modules/custom/audit_dep_fixture/audit_dep_fixture.module', $file['file']);
    $this->assertSame([
      'DrupalRector\\Drupal10\\Rector\\Deprecation\\ReplaceRequestTimeConstantRector',
      'DrupalRector\\Drupal11\\Rector\\Deprecation\\ReplaceHideShowWithPrintedRector',
    ], $file['rules']);
    $this->assertSame([[14, 14], [18, 18]], $file['blocks']);
  }

  /**
   * Tests the original-line ranges of hand-written diffs.
   *
   * @param string $diff
   *   The unified diff.
   * @param array<int, array{0: int, 1: int}> $expected
   *   The expected blocks.
   *
   * @covers ::changeBlocks
   * @dataProvider diffProvider
   */
  #[DataProvider('diffProvider')]
  public function testChangeBlocks(string $diff, array $expected): void {
    $this->assertSame($expected, (new RectorReportParser())->changeBlocks($diff));
  }

  /**
   * Provides diffs with their change blocks.
   *
   * @return array<string, array{0: string, 1: array<int, array{0: int, 1: int}>}>
   *   The cases.
   */
  public static function diffProvider(): array {
    $headers = "--- Original\n+++ New\n";
    // phpcs:disable Drupal.Arrays.Array.LongLineDeclaration -- One row per case.
    return [
      'multi-line removal' => [$headers . "@@ -8,7 +8,5 @@\n a\n b\n-x\n-y\n-z\n+w\n c\n", [[10, 12]]],
      'two hunks' => [$headers . "@@ -1,3 +1,3 @@\n a\n-b\n+B\n c\n@@ -20,3 +20,3 @@\n d\n-e\n+E\n f\n", [[2, 2], [21, 21]]],
      'pure insertion anchors on the next line' => [$headers . "@@ -5,2 +5,3 @@\n a\n+new\n b\n", [[6, 6]]],
      'no newline marker is ignored' => [$headers . "@@ -3,2 +3,2 @@\n-old\n\\ No newline at end of file\n+new\n\\ No newline at end of file\n", [[3, 3]]],
      'hunk header without counts' => [$headers . "@@ -6 +6 @@\n-a\n+b\n", [[6, 6]]],
      'change at the end of the diff' => [$headers . "@@ -1,2 +1,2 @@\n a\n-b\n+c", [[2, 2]]],
      'no hunk' => [$headers, []],
    ];
    // phpcs:enable Drupal.Arrays.Array.LongLineDeclaration
  }

  /**
   * Tests output that is not a report gives NULL.
   *
   * @covers ::parse
   */
  public function testParseRejectsOtherOutput(): void {
    $parser = new RectorReportParser();

    $this->assertNull($parser->parse('not json'));
    $this->assertNull($parser->parse('{"totals":{}}'));
  }

  /**
   * Tests a report with errors exposes the messages and has no files.
   *
   * @covers ::parse
   */
  public function testParseReportWithErrors(): void {
    $json = '{"totals":{"changed_files":0,"errors":1},"errors":[{"message":"System error: \"The installed package json not found.\"","file":"web/x.php"}]}';

    $this->assertSame([
      'errors' => 1,
      'error_messages' => ['System error: "The installed package json not found."'],
      'files' => [],
    ], (new RectorReportParser())->parse($json));
  }

  /**
   * Tests a run without changes and without errors is a valid report.
   *
   * @covers ::parse
   */
  public function testParseCleanReport(): void {
    $this->assertSame(
      ['errors' => 0, 'error_messages' => [], 'files' => []],
      (new RectorReportParser())->parse('{"totals":{"changed_files":0,"errors":0}}')
    );
  }

}
