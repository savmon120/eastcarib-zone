<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Service;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for AuditComponentBuilder service.
 *
 * @coversDefaultClass \Drupal\audit\Service\AuditComponentBuilder
 * @group audit
 */
#[Group('audit')]
class AuditComponentBuilderTest extends UnitTestCase {

  /**
   * The service under test.
   *
   * @var \Drupal\audit\Service\AuditComponentBuilder
   */
  protected $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    /** @var \Drupal\Core\StringTranslation\TranslationInterface $stub */
    $stub = $this->getStringTranslationStub();
    $this->builder = new AuditComponentBuilder($stub);
  }

  /**
   * Table() tests.
   */

  /**
   * Tests table() returns correct render array with headers and rows.
   *
   * @covers ::table
   */
  public function testTableReturnsRenderArray(): void {
    $headers = ['Name', 'Status'];
    $rows = [['Node', 'Enabled']];

    $result = $this->builder->table($headers, $rows);

    $this->assertEquals('audit_table', $result['#theme']);
    $this->assertEquals($headers, $result['#headers']);
    $this->assertEquals($rows, $result['#rows']);
    $this->assertNotEmpty($result['#empty']);
    $this->assertNull($result['#caption']);
  }

  /**
   * Tests table() with custom options.
   *
   * @covers ::table
   */
  public function testTableWithOptions(): void {
    $result = $this->builder->table(
      ['Col'],
      [],
      ['empty' => 'Nothing here', 'caption' => 'My Table']
    );

    $this->assertEquals('Nothing here', $result['#empty']);
    $this->assertEquals('My Table', $result['#caption']);
  }

  /**
   * Tests table() with empty rows uses default empty message.
   *
   * @covers ::table
   */
  public function testTableWithEmptyRowsUsesDefaultEmptyMessage(): void {
    $result = $this->builder->table(['Header'], []);

    $this->assertNotEmpty($result['#empty']);
    $this->assertIsString($result['#empty']);
  }

  /**
   * Tests table() with complex header and row structures.
   *
   * @covers ::table
   */
  public function testTableWithComplexHeadersAndRows(): void {
    $headers = [
      ['label' => 'Name', 'align' => 'left', 'width' => '200px'],
      'Simple Header',
    ];
    $rows = [
      ['cells' => ['Cell 1', 'Cell 2'], 'severity' => 'error'],
    ];

    $result = $this->builder->table($headers, $rows);

    $this->assertCount(2, $result['#headers']);
    $this->assertCount(1, $result['#rows']);
  }

  /**
   * Score() tests.
   */

  /**
   * Tests score() returns correct render array.
   *
   * @covers ::score
   */
  public function testScoreReturnsRenderArray(): void {
    $result = $this->builder->score(85, 'Status', 'large');

    $this->assertEquals('audit_score', $result['#theme']);
    $this->assertEquals(85, $result['#score']);
    $this->assertEquals('Status', $result['#label']);
    $this->assertEquals('large', $result['#size']);
  }

  /**
   * Tests score() rounds float values.
   *
   * @covers ::score
   */
  public function testScoreRoundsFloat(): void {
    $result = $this->builder->score(85.6);

    $this->assertEquals(86, $result['#score']);
    $this->assertIsInt($result['#score']);
  }

  /**
   * Tests score() with default parameters.
   *
   * @covers ::score
   */
  public function testScoreWithDefaults(): void {
    $result = $this->builder->score(50);

    $this->assertEquals(50, $result['#score']);
    $this->assertEquals('', $result['#label']);
    $this->assertEquals('large', $result['#size']);
  }

  /**
   * Tests score() with negative value.
   *
   * @covers ::score
   */
  public function testScoreWithNegativeValue(): void {
    $result = $this->builder->score(-10);

    $this->assertEquals(-10, $result['#score']);
  }

  /**
   * Tests score() with zero value.
   *
   * @covers ::score
   */
  public function testScoreWithZeroValue(): void {
    $result = $this->builder->score(0, 'Empty');

    $this->assertEquals(0, $result['#score']);
  }

  /**
   * Tests score() with various sizes.
   *
   * @covers ::score
   * @dataProvider scoreSizeProvider
   */
  #[DataProvider('scoreSizeProvider')]
  public function testScoreWithDifferentSizes(string $size): void {
    $result = $this->builder->score(75, 'Test', $size);

    $this->assertEquals($size, $result['#size']);
  }

  /**
   * Data provider for score sizes.
   *
   * @return array<string, array<string>>
   *   Test data.
   */
  public static function scoreSizeProvider(): array {
    return [
      'large' => ['large'],
      'medium' => ['medium'],
      'small' => ['small'],
      'mini' => ['mini'],
    ];
  }

  /**
   * Message() tests.
   */

  /**
   * Tests message() returns correct render array.
   *
   * @covers ::message
   */
  public function testMessageReturnsRenderArray(): void {
    $result = $this->builder->message('All checks passed.', 'success');

    $this->assertEquals('audit_message', $result['#theme']);
    $this->assertEquals('All checks passed.', $result['#message']);
    $this->assertEquals('success', $result['#type']);
  }

  /**
   * Tests message() uses default type info.
   *
   * @covers ::message
   */
  public function testMessageDefaultTypeIsInfo(): void {
    $result = $this->builder->message('General notice.');

    $this->assertEquals('info', $result['#type']);
  }

  /**
   * Tests message() with various types.
   *
   * @covers ::message
   * @dataProvider messageTypeProvider
   */
  #[DataProvider('messageTypeProvider')]
  public function testMessageWithDifferentTypes(string $type): void {
    $result = $this->builder->message('Test', $type);

    $this->assertEquals($type, $result['#type']);
  }

  /**
   * Data provider for message types.
   *
   * @return array<string, array<string>>
   *   Test data.
   */
  public static function messageTypeProvider(): array {
    return [
      'info' => ['info'],
      'success' => ['success'],
      'warning' => ['warning'],
      'error' => ['error'],
    ];
  }

  /**
   * Badge() tests.
   */

  /**
   * Tests badge() generates correct HTML.
   *
   * @covers ::badge
   */
  public function testBadgeGeneratesHtml(): void {
    $result = $this->builder->badge('Enabled', 'success');

    $this->assertStringContainsString('audit-badge', $result);
    $this->assertStringContainsString('audit-badge--success', $result);
    $this->assertStringContainsString('Enabled', $result);
  }

  /**
   * Tests badge() uses neutral as default variant.
   *
   * @covers ::badge
   */
  public function testBadgeDefaultVariantIsNeutral(): void {
    $result = $this->builder->badge('Default');

    $this->assertStringContainsString('audit-badge--neutral', $result);
  }

  /**
   * Tests badge() escapes HTML entities in label.
   *
   * @covers ::badge
   */
  public function testBadgeEscapesHtmlInLabel(): void {
    $result = $this->builder->badge('<script>alert("xss")</script>', 'error');

    $this->assertStringNotContainsString('<script>', $result);
    $this->assertStringContainsString('&lt;script&gt;', $result);
  }

  /**
   * Tests badge() escapes HTML entities in variant.
   *
   * @covers ::badge
   */
  public function testBadgeEscapesHtmlInVariant(): void {
    $result = $this->builder->badge('Test', '"><script>');

    $this->assertStringNotContainsString('"><script>', $result);
  }

  /**
   * Tests badge() with various variants.
   *
   * @covers ::badge
   * @dataProvider badgeVariantProvider
   */
  #[DataProvider('badgeVariantProvider')]
  public function testBadgeWithDifferentVariants(string $variant): void {
    $result = $this->builder->badge('Label', $variant);

    $this->assertStringContainsString('audit-badge--' . $variant, $result);
  }

  /**
   * Data provider for badge variants.
   *
   * @return array<string, array<string>>
   *   Test data.
   */
  public static function badgeVariantProvider(): array {
    return [
      'success' => ['success'],
      'warning' => ['warning'],
      'error' => ['error'],
      'info' => ['info'],
      'neutral' => ['neutral'],
    ];
  }

  /**
   * IssueList() tests.
   */

  /**
   * Tests issueList() returns correct render array.
   *
   * @covers ::issueList
   */
  public function testIssueListReturnsRenderArray(): void {
    $issues = [
      ['#theme' => 'audit_issue', '#severity' => 'error'],
    ];

    $result = $this->builder->issueList($issues);

    $this->assertEquals('audit_issue_list', $result['#theme']);
    $this->assertCount(1, $result['#issues']);
    $this->assertNotEmpty($result['#empty']);
  }

  /**
   * Tests issueList() with custom empty message.
   *
   * @covers ::issueList
   */
  public function testIssueListWithCustomEmptyMessage(): void {
    $result = $this->builder->issueList([], 'No problems detected.');

    $this->assertEquals('No problems detected.', $result['#empty']);
  }

  /**
   * Tests issueList() uses default empty message when null.
   *
   * @covers ::issueList
   */
  public function testIssueListDefaultEmptyMessage(): void {
    $result = $this->builder->issueList([]);

    $this->assertNotEmpty($result['#empty']);
    $this->assertIsString($result['#empty']);
  }

  /**
   * Tests issueList() with custom filters includes JSON config.
   *
   * @covers ::issueList
   */
  public function testIssueListWithCustomFilters(): void {
    $filters = [
      'entity_type' => [
        'label' => 'Entity Type',
        'attribute' => 'data-entity-type',
        'styled' => TRUE,
      ],
    ];

    $result = $this->builder->issueList([], NULL, $filters);

    $this->assertArrayHasKey('#custom_filters', $result);
    $decoded = json_decode($result['#custom_filters'], TRUE);
    $this->assertArrayHasKey('entity_type', $decoded);
    $this->assertEquals('Entity Type', $decoded['entity_type']['label']);
  }

  /**
   * Tests issueList() without custom filters omits custom_filters key.
   *
   * @covers ::issueList
   */
  public function testIssueListWithoutFiltersOmitsCustomFiltersKey(): void {
    $result = $this->builder->issueList([]);

    $this->assertArrayNotHasKey('#custom_filters', $result);
  }

  /**
   * Tests issueList() with multiple issues.
   *
   * @covers ::issueList
   */
  public function testIssueListWithMultipleIssues(): void {
    $issues = [
      ['#theme' => 'audit_issue', '#severity' => 'error'],
      ['#theme' => 'audit_issue', '#severity' => 'warning'],
      ['#theme' => 'audit_issue', '#severity' => 'notice'],
    ];

    $result = $this->builder->issueList($issues);

    $this->assertCount(3, $result['#issues']);
  }

  /**
   * CounterBadges() tests.
   */

  /**
   * Tests counterBadges() with errors, warnings, and notices.
   *
   * @covers ::counterBadges
   */
  public function testCounterBadgesWithAllTypes(): void {
    $result = $this->builder->counterBadges([
      'errors' => 2,
      'warnings' => 5,
      'notices' => 3,
    ]);

    $this->assertStringContainsString('audit-summary-badge--error', $result);
    $this->assertStringContainsString('audit-summary-badge--warning', $result);
    $this->assertStringContainsString('audit-summary-badge--notice', $result);
  }

  /**
   * Tests counterBadges() with zero total shows OK badge.
   *
   * @covers ::counterBadges
   */
  public function testCounterBadgesWithZeroTotalShowsOk(): void {
    $result = $this->builder->counterBadges([
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
    ]);

    $this->assertStringContainsString('audit-summary-badge--ok', $result);
  }

  /**
   * Tests counterBadges() with only errors.
   *
   * @covers ::counterBadges
   */
  public function testCounterBadgesWithOnlyErrors(): void {
    $result = $this->builder->counterBadges([
      'errors' => 3,
      'warnings' => 0,
      'notices' => 0,
    ]);

    $this->assertStringContainsString('audit-summary-badge--error', $result);
    $this->assertStringNotContainsString('audit-summary-badge--warning', $result);
    $this->assertStringNotContainsString('audit-summary-badge--notice', $result);
  }

  /**
   * Tests counterBadges() with only warnings.
   *
   * @covers ::counterBadges
   */
  public function testCounterBadgesWithOnlyWarnings(): void {
    $result = $this->builder->counterBadges([
      'errors' => 0,
      'warnings' => 2,
      'notices' => 0,
    ]);

    $this->assertStringNotContainsString('audit-summary-badge--error', $result);
    $this->assertStringContainsString('audit-summary-badge--warning', $result);
  }

  /**
   * Tests counterBadges() with custom total and zero sub-counts shows analyzed.
   *
   * @covers ::counterBadges
   */
  public function testCounterBadgesWithCustomTotalAndZeroSubCounts(): void {
    $result = $this->builder->counterBadges([
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total' => 15,
    ]);

    $this->assertStringContainsString('audit-summary-badge--ok', $result);
    $this->assertStringContainsString('15', $result);
  }

  /**
   * Tests counterBadges() with singular error count.
   *
   * @covers ::counterBadges
   * @covers ::formatPlural
   */
  public function testCounterBadgesSingularError(): void {
    $result = $this->builder->counterBadges([
      'errors' => 1,
      'warnings' => 0,
      'notices' => 0,
    ]);

    $this->assertStringContainsString('1 error', $result);
    $this->assertStringNotContainsString('1 errors', $result);
  }

  /**
   * Tests counterBadges() with plural error count.
   *
   * @covers ::counterBadges
   * @covers ::formatPlural
   */
  public function testCounterBadgesPluralErrors(): void {
    $result = $this->builder->counterBadges([
      'errors' => 5,
      'warnings' => 0,
      'notices' => 0,
    ]);

    $this->assertStringContainsString('5 errors', $result);
  }

  /**
   * Tests counterBadges() with singular warning count.
   *
   * @covers ::counterBadges
   * @covers ::formatPlural
   */
  public function testCounterBadgesSingularWarning(): void {
    $result = $this->builder->counterBadges([
      'errors' => 0,
      'warnings' => 1,
      'notices' => 0,
    ]);

    $this->assertStringContainsString('1 warning', $result);
    $this->assertStringNotContainsString('1 warnings', $result);
  }

  /**
   * Tests counterBadges() with singular notice count.
   *
   * @covers ::counterBadges
   * @covers ::formatPlural
   */
  public function testCounterBadgesSingularNotice(): void {
    $result = $this->builder->counterBadges([
      'errors' => 0,
      'warnings' => 0,
      'notices' => 1,
    ]);

    $this->assertStringContainsString('1 notice', $result);
    $this->assertStringNotContainsString('1 notices', $result);
  }

  /**
   * Tests counterBadges() with missing keys defaults to zero.
   *
   * @covers ::counterBadges
   */
  public function testCounterBadgesWithMissingKeysDefaultsToZero(): void {
    $result = $this->builder->counterBadges([]);

    $this->assertStringContainsString('audit-summary-badge--ok', $result);
  }

  /**
   * Section() tests.
   */

  /**
   * Tests section() returns correct render array.
   *
   * @covers ::section
   */
  public function testSectionReturnsRenderArray(): void {
    $content = ['#markup' => '<p>Content</p>'];
    $result = $this->builder->section('My Section', $content);

    $this->assertEquals('audit_section', $result['#theme']);
    $this->assertEquals('My Section', $result['#title']);
    $this->assertEquals($content, $result['#content']);
    $this->assertFalse($result['#open']);
    $this->assertNull($result['#severity']);
    $this->assertNull($result['#description']);
    $this->assertNull($result['#score']);
    $this->assertNull($result['#counters']);
    $this->assertNull($result['#file_types']);
  }

  /**
   * Tests section() with all options.
   *
   * @covers ::section
   */
  public function testSectionWithAllOptions(): void {
    $score_render = ['#theme' => 'audit_score'];
    $counters_render = ['#markup' => 'badges'];

    $result = $this->builder->section('Title', ['#markup' => 'body'], [
      'open' => TRUE,
      'severity' => 'error',
      'description' => 'A description',
      'score' => $score_render,
      'counters' => $counters_render,
      'file_types' => ['php', 'twig'],
    ]);

    $this->assertTrue($result['#open']);
    $this->assertEquals('error', $result['#severity']);
    $this->assertEquals('A description', $result['#description']);
    $this->assertEquals($score_render, $result['#score']);
    $this->assertEquals($counters_render, $result['#counters']);
    $this->assertEquals(['php', 'twig'], $result['#file_types']);
  }

  /**
   * Code() tests.
   */

  /**
   * Tests code() returns correct render array.
   *
   * @covers ::code
   */
  public function testCodeReturnsRenderArray(): void {
    $lines = [
      ['number' => 1, 'content' => '<?php', 'is_highlight' => FALSE],
      ['number' => 2, 'content' => 'echo "hello";', 'is_highlight' => TRUE],
    ];

    $result = $this->builder->code($lines);

    $this->assertEquals('audit_code', $result['#theme']);
    $this->assertCount(2, $result['#lines']);
    $this->assertNull($result['#highlight_line']);
    $this->assertEquals('error', $result['#severity']);
    $this->assertNull($result['#language']);
  }

  /**
   * Tests code() with options.
   *
   * @covers ::code
   */
  public function testCodeWithOptions(): void {
    $result = $this->builder->code([], [
      'highlight_line' => 5,
      'severity' => 'warning',
      'language' => 'php',
    ]);

    $this->assertEquals(5, $result['#highlight_line']);
    $this->assertEquals('warning', $result['#severity']);
    $this->assertEquals('php', $result['#language']);
  }

  /**
   * Factor() tests.
   */

  /**
   * Tests factor() returns correct render array.
   *
   * @covers ::factor
   */
  public function testFactorReturnsRenderArray(): void {
    $badges = [['value' => 3, 'type' => 'error']];
    $result = $this->builder->factor(75, 'PHP Version', 'Check PHP', $badges);

    $this->assertEquals('audit_factor', $result['#theme']);
    $this->assertEquals(75, $result['#score']);
    $this->assertEquals('PHP Version', $result['#label']);
    $this->assertEquals('Check PHP', $result['#description']);
    $this->assertEquals($badges, $result['#badges']);
  }

  /**
   * Tests factor() rounds float score.
   *
   * @covers ::factor
   */
  public function testFactorRoundsFloatScore(): void {
    $result = $this->builder->factor(72.7, 'Test');

    $this->assertEquals(73, $result['#score']);
    $this->assertIsInt($result['#score']);
  }

  /**
   * Tests factor() with defaults.
   *
   * @covers ::factor
   */
  public function testFactorWithDefaults(): void {
    $result = $this->builder->factor(50, 'Factor');

    $this->assertEquals('', $result['#description']);
    $this->assertEmpty($result['#badges']);
  }

  /**
   * Item() tests.
   */

  /**
   * Tests item() returns correct render array.
   *
   * @covers ::item
   */
  public function testItemReturnsRenderArray(): void {
    $result = $this->builder->item('Cron', [
      'icon' => 'check',
      'machine_name' => 'cron_job',
      'description' => 'Cron is running.',
      'severity' => 'success',
    ]);

    $this->assertEquals('audit_item', $result['#theme']);
    $this->assertEquals('Cron', $result['#label']);
    $this->assertEquals('check', $result['#icon']);
    $this->assertEquals('cron_job', $result['#machine_name']);
    $this->assertEquals('Cron is running.', $result['#description']);
    $this->assertEquals('success', $result['#severity']);
  }

  /**
   * Tests item() with defaults.
   *
   * @covers ::item
   */
  public function testItemWithDefaults(): void {
    $result = $this->builder->item('Simple');

    $this->assertEquals('Simple', $result['#label']);
    $this->assertNull($result['#icon']);
    $this->assertNull($result['#machine_name']);
    $this->assertNull($result['#description']);
    $this->assertNull($result['#severity']);
  }

  /**
   * Issue() tests.
   */

  /**
   * Tests issue() returns correct render array.
   *
   * @covers ::issue
   */
  public function testIssueReturnsRenderArray(): void {
    $result = $this->builder->issue([
      'severity' => 'error',
      'code' => 'PHP_VERSION',
      'label' => 'Outdated PHP',
      'file' => '/var/www/html/index.php',
      'line' => 10,
      'description' => 'Upgrade PHP.',
      'tags' => ['compatibility'],
      'fixable' => TRUE,
      'custom_data' => ['entity-type' => 'node'],
    ]);

    $this->assertEquals('audit_issue', $result['#theme']);
    $this->assertEquals('error', $result['#severity']);
    $this->assertEquals('PHP_VERSION', $result['#code']);
    $this->assertEquals('Outdated PHP', $result['#label']);
    $this->assertEquals('/var/www/html/index.php', $result['#file']);
    $this->assertEquals(10, $result['#line']);
    $this->assertEquals('Upgrade PHP.', $result['#description']);
    $this->assertNull($result['#code_snippet']);
    $this->assertEquals(['compatibility'], $result['#tags']);
    $this->assertTrue($result['#fixable']);
    $this->assertEquals(['entity-type' => 'node'], $result['#custom_data']);
  }

  /**
   * Tests issue() with default values.
   *
   * @covers ::issue
   */
  public function testIssueWithDefaults(): void {
    $result = $this->builder->issue([]);

    $this->assertNull($result['#severity']);
    $this->assertEquals('', $result['#code']);
    $this->assertEquals('', $result['#label']);
    $this->assertEquals('', $result['#file']);
    $this->assertNull($result['#line']);
    $this->assertNull($result['#description']);
    $this->assertNull($result['#code_snippet']);
    $this->assertEmpty($result['#tags']);
    $this->assertFalse($result['#fixable']);
    $this->assertEmpty($result['#custom_data']);
  }

  /**
   * Header(), row(), cell() helper tests.
   */

  /**
   * Tests header() returns correct definition.
   *
   * @covers ::header
   */
  public function testHeaderReturnsDefinition(): void {
    $result = $this->builder->header('Name', 'left', '200px');

    $this->assertEquals('Name', $result['#label']);
    $this->assertEquals('left', $result['#align']);
    $this->assertEquals('200px', $result['#width']);
  }

  /**
   * Tests header() without optional parameters.
   *
   * @covers ::header
   */
  public function testHeaderWithoutOptionalParams(): void {
    $result = $this->builder->header('Simple');

    $this->assertEquals('Simple', $result['#label']);
    $this->assertArrayNotHasKey('#align', $result);
    $this->assertArrayNotHasKey('#width', $result);
  }

  /**
   * Tests row() returns correct definition.
   *
   * @covers ::row
   */
  public function testRowReturnsDefinition(): void {
    $cells = ['Cell 1', 'Cell 2'];
    $result = $this->builder->row($cells, 'error');

    $this->assertEquals($cells, $result['#cells']);
    $this->assertEquals('error', $result['#severity']);
  }

  /**
   * Tests row() without severity.
   *
   * @covers ::row
   */
  public function testRowWithoutSeverity(): void {
    $result = $this->builder->row(['Cell']);

    $this->assertArrayNotHasKey('#severity', $result);
  }

  /**
   * Tests cell() returns correct definition.
   *
   * @covers ::cell
   */
  public function testCellReturnsDefinition(): void {
    $result = $this->builder->cell('Content', [
      'align' => 'center',
      'status' => 'ok',
      'nowrap' => TRUE,
    ]);

    $this->assertEquals('Content', $result['#content']);
    $this->assertEquals('center', $result['#align']);
    $this->assertEquals('ok', $result['#status']);
    $this->assertTrue($result['#nowrap']);
  }

  /**
   * Tests cell() without options.
   *
   * @covers ::cell
   */
  public function testCellWithoutOptions(): void {
    $result = $this->builder->cell('Simple text');

    $this->assertEquals('Simple text', $result['#content']);
    $this->assertCount(1, $result);
  }

  /**
   * Icon() tests.
   */

  /**
   * Tests icon() generates correct HTML for known types.
   *
   * @covers ::icon
   * @dataProvider iconTypeProvider
   */
  #[DataProvider('iconTypeProvider')]
  public function testIconGeneratesCorrectHtml(string $type, string $symbol): void {
    $result = $this->builder->icon($type);

    $this->assertStringContainsString('audit-icon', $result);
    $this->assertStringContainsString('audit-icon--' . $type, $result);
    $this->assertStringContainsString($symbol, $result);
    $this->assertStringContainsString('aria-label', $result);
  }

  /**
   * Data provider for icon types.
   *
   * @return array<string, array<string>>
   *   Test data.
   */
  public static function iconTypeProvider(): array {
    return [
      'check' => ['check', '✓'],
      'cross' => ['cross', '✗'],
      'warning' => ['warning', '⚠'],
      'info' => ['info', 'ℹ'],
      'dash' => ['dash', '—'],
    ];
  }

  /**
   * Tests icon() falls back to dash for unknown type.
   *
   * @covers ::icon
   */
  public function testIconFallsBackToDash(): void {
    $result = $this->builder->icon('unknown_type');

    $this->assertStringContainsString('—', $result);
  }

  /**
   * ItemName() tests.
   */

  /**
   * Tests itemName() with label only.
   *
   * @covers ::itemName
   */
  public function testItemNameLabelOnly(): void {
    $result = $this->builder->itemName('Article');

    $this->assertStringContainsString('<strong>Article</strong>', $result);
    $this->assertStringNotContainsString('<code', $result);
  }

  /**
   * Tests itemName() with label and machine name.
   *
   * @covers ::itemName
   */
  public function testItemNameWithMachineName(): void {
    $result = $this->builder->itemName('Article', 'article');

    $this->assertStringContainsString('<strong>Article</strong>', $result);
    $this->assertStringContainsString('<code class="audit-machine">article</code>', $result);
  }

  /**
   * Tests itemName() with null machine name.
   *
   * @covers ::itemName
   */
  public function testItemNameWithNullMachineName(): void {
    $result = $this->builder->itemName('Test', NULL);

    $this->assertStringNotContainsString('<code', $result);
  }

  /**
   * Tests itemName() with empty string machine name.
   *
   * @covers ::itemName
   */
  public function testItemNameWithEmptyMachineName(): void {
    $result = $this->builder->itemName('Test', '');

    $this->assertStringNotContainsString('<code', $result);
  }

  /**
   * Tests itemName() escapes HTML in label.
   *
   * @covers ::itemName
   */
  public function testItemNameEscapesLabel(): void {
    $result = $this->builder->itemName('<em>Bold</em>');

    $this->assertStringNotContainsString('<em>', $result);
    $this->assertStringContainsString('&lt;em&gt;', $result);
  }

  /**
   * Number() tests.
   */

  /**
   * Tests number() formats without thresholds.
   *
   * @covers ::number
   */
  public function testNumberWithoutThresholds(): void {
    $result = $this->builder->number(1500);

    $this->assertStringContainsString('audit-num', $result);
    $this->assertStringContainsString('1,500', $result);
    $this->assertStringNotContainsString('audit-num--error', $result);
    $this->assertStringNotContainsString('audit-num--warning', $result);
  }

  /**
   * Tests number() applies error class at error threshold.
   *
   * @covers ::number
   */
  public function testNumberWithErrorThreshold(): void {
    $result = $this->builder->number(100, ['error' => 50]);

    $this->assertStringContainsString('audit-num--error', $result);
  }

  /**
   * Tests number() applies warning class at warning threshold.
   *
   * @covers ::number
   */
  public function testNumberWithWarningThreshold(): void {
    $result = $this->builder->number(30, ['warning' => 20, 'error' => 50]);

    $this->assertStringContainsString('audit-num--warning', $result);
    $this->assertStringNotContainsString('audit-num--error', $result);
  }

  /**
   * Tests number() prioritizes error over warning.
   *
   * @covers ::number
   */
  public function testNumberErrorTakesPrecedence(): void {
    $result = $this->builder->number(100, ['warning' => 20, 'error' => 50]);

    $this->assertStringContainsString('audit-num--error', $result);
    $this->assertStringNotContainsString('audit-num--warning', $result);
  }

  /**
   * Tests number() with zero value.
   *
   * @covers ::number
   */
  public function testNumberWithZero(): void {
    $result = $this->builder->number(0);

    $this->assertStringContainsString('0', $result);
  }

  /**
   * ScoreSection() tests.
   */

  /**
   * Tests scoreSection() with factors.
   *
   * @covers ::scoreSection
   */
  public function testScoreSectionWithFactors(): void {
    $factors = [
      'php' => [
        'score' => 90,
        'label' => 'PHP Version',
        'description' => 'Good',
        'badges' => [],
      ],
      'db' => [
        'score' => 80,
        'label' => 'Database',
      ],
    ];

    $result = $this->builder->scoreSection($factors);

    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('php', $result);
    $this->assertArrayHasKey('db', $result);
    $this->assertEquals('audit_factor', $result['php']['#theme']);
    $this->assertEquals(90, $result['php']['#score']);
    $this->assertEquals(80, $result['db']['#score']);
  }

  /**
   * Tests scoreSection() returns empty array for empty factors.
   *
   * @covers ::scoreSection
   */
  public function testScoreSectionEmptyFactors(): void {
    $result = $this->builder->scoreSection([]);

    $this->assertEmpty($result);
  }

  /**
   * Tests scoreSection() handles missing factor keys gracefully.
   *
   * @covers ::scoreSection
   */
  public function testScoreSectionHandlesMissingKeys(): void {
    $factors = [
      'minimal' => [],
    ];

    $result = $this->builder->scoreSection($factors);

    $this->assertArrayHasKey('minimal', $result);
    $this->assertEquals(0, $result['minimal']['#score']);
    $this->assertEquals('', $result['minimal']['#label']);
  }

  /**
   * CalculateCounters() tests.
   */

  /**
   * Tests calculateCounters() with mixed severity results.
   *
   * @covers ::calculateCounters
   */
  public function testCalculateCountersWithMixedSeverity(): void {
    $data = [
      'results' => [
        ['severity' => 'error'],
        ['severity' => 'error'],
        ['severity' => 'warning'],
        ['severity' => 'notice'],
        ['severity' => 'info'],
        ['severity' => 'unknown'],
      ],
    ];

    $counters = $this->builder->calculateCounters($data);

    $this->assertEquals(2, $counters['errors']);
    $this->assertEquals(1, $counters['warnings']);
    $this->assertEquals(1, $counters['notices']);
    $this->assertEquals(2, $counters['info']);
    $this->assertEquals(6, $counters['total']);
  }

  /**
   * Tests calculateCounters() with empty results.
   *
   * @covers ::calculateCounters
   */
  public function testCalculateCountersWithEmptyResults(): void {
    $counters = $this->builder->calculateCounters(['results' => []]);

    $this->assertEquals(0, $counters['errors']);
    $this->assertEquals(0, $counters['warnings']);
    $this->assertEquals(0, $counters['notices']);
    $this->assertEquals(0, $counters['info']);
    $this->assertEquals(0, $counters['total']);
  }

  /**
   * Tests calculateCounters() with missing results key.
   *
   * @covers ::calculateCounters
   */
  public function testCalculateCountersWithMissingResultsKey(): void {
    $counters = $this->builder->calculateCounters([]);

    $this->assertEquals(0, $counters['total']);
  }

  /**
   * Tests calculateCounters() with missing severity defaults to info.
   *
   * @covers ::calculateCounters
   */
  public function testCalculateCountersDefaultsToInfo(): void {
    $data = [
      'results' => [
        ['message' => 'no severity'],
      ],
    ];

    $counters = $this->builder->calculateCounters($data);

    $this->assertEquals(1, $counters['info']);
    $this->assertEquals(0, $counters['errors']);
  }

  /**
   * NormalizeSeverity() tests.
   */

  /**
   * Tests normalizeSeverity() returns null for info.
   *
   * @covers ::normalizeSeverity
   */
  public function testNormalizeSeverityReturnsNullForInfo(): void {
    $this->assertNull($this->builder->normalizeSeverity('info'));
  }

  /**
   * Tests normalizeSeverity() passes through other severities.
   *
   * @covers ::normalizeSeverity
   * @dataProvider severityProvider
   */
  #[DataProvider('severityProvider')]
  public function testNormalizeSeverityPassesThrough(string $severity): void {
    $this->assertEquals($severity, $this->builder->normalizeSeverity($severity));
  }

  /**
   * Data provider for non-info severities.
   *
   * @return array<string, array<string>>
   *   Test data.
   */
  public static function severityProvider(): array {
    return [
      'error' => ['error'],
      'warning' => ['warning'],
      'notice' => ['notice'],
    ];
  }

  /**
   * GetFileLanguage() tests.
   */

  /**
   * Tests getFileLanguage() maps extensions correctly.
   *
   * @covers ::getFileLanguage
   * @dataProvider fileLanguageProvider
   */
  #[DataProvider('fileLanguageProvider')]
  public function testGetFileLanguageMapsExtensions(string $file, string $expected): void {
    $this->assertEquals($expected, $this->builder->getFileLanguage($file));
  }

  /**
   * Data provider for file language mapping.
   *
   * @return array<string, array<string>>
   *   Test data.
   */
  public static function fileLanguageProvider(): array {
    return [
      'twig' => ['templates/node.html.twig', 'twig'],
      'php' => ['src/Service.php', 'php'],
      'module' => ['mymodule.module', 'php'],
      'inc' => ['includes/file.inc', 'php'],
      'install' => ['mymodule.install', 'php'],
      'theme' => ['mytheme.theme', 'php'],
      'yml' => ['config/settings.yml', 'yaml'],
      'yaml' => ['config/settings.yaml', 'yaml'],
      'js' => ['js/app.js', 'javascript'],
      'css' => ['css/style.css', 'css'],
      'json' => ['composer.json', 'json'],
      'html' => ['index.html', 'html'],
      'htm' => ['page.htm', 'html'],
      'unknown' => ['file.xyz', 'text'],
      'no extension' => ['Makefile', 'text'],
    ];
  }

  /**
   * ClearFileCache() tests.
   */

  /**
   * Tests clearFileCache() resets the cache.
   *
   * @covers ::clearFileCache
   */
  public function testClearFileCacheResets(): void {
    // Call clearFileCache - ensure no exception thrown.
    $this->builder->clearFileCache();

    // Call again to ensure it's idempotent.
    $this->builder->clearFileCache();

    // Assert no exception was thrown (test reaches this point).
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertTrue(TRUE);
  }

  /**
   * BuildIssueListFromResults() tests.
   */

  /**
   * Tests buildIssueListFromResults() returns success for empty results.
   *
   * @covers ::buildIssueListFromResults
   */
  public function testBuildIssueListFromResultsEmptyReturnsSuccess(): void {
    $result = $this->builder->buildIssueListFromResults(
      [],
      'No issues found.',
      function (array $item): array {
        return [];
      }
    );

    $this->assertArrayHasKey('message', $result);
    $this->assertEquals('audit_message', $result['message']['#theme']);
    $this->assertEquals('No issues found.', $result['message']['#message']);
    $this->assertEquals('success', $result['message']['#type']);
  }

  /**
   * Tests buildIssueListFromResults() maps results to issue list.
   *
   * @covers ::buildIssueListFromResults
   */
  public function testBuildIssueListFromResultsMapsResults(): void {
    $results = [
      ['severity' => 'error', 'message' => 'Problem 1'],
      ['severity' => 'warning', 'message' => 'Problem 2'],
    ];

    $result = $this->builder->buildIssueListFromResults(
      $results,
      'All good.',
      function (array $item): array {
        return [
          'severity' => $item['severity'],
          'label' => $item['message'],
          'code' => 'TEST_CODE',
        ];
      }
    );

    $this->assertArrayHasKey('issues', $result);
    $this->assertEquals('audit_issue_list', $result['issues']['#theme']);
    $this->assertCount(2, $result['issues']['#issues']);
  }

  /**
   * Tests buildIssueListFromResults() skips empty mapper returns.
   *
   * @covers ::buildIssueListFromResults
   */
  public function testBuildIssueListFromResultsSkipsEmptyMapperReturns(): void {
    $results = [
      ['severity' => 'error', 'message' => 'Keep this'],
      ['severity' => 'info', 'message' => 'Skip this'],
    ];

    $result = $this->builder->buildIssueListFromResults(
      $results,
      'All good.',
      function (array $item): array {
        if ($item['severity'] === 'info') {
          return [];
        }
        return ['severity' => $item['severity'], 'label' => $item['message']];
      }
    );

    $this->assertArrayHasKey('issues', $result);
    $this->assertCount(1, $result['issues']['#issues']);
  }

  /**
   * Tests buildIssueListFromResults() returns success when all mapped empty.
   *
   * @covers ::buildIssueListFromResults
   */
  public function testBuildIssueListFromResultsReturnsSuccessWhenAllMappedEmpty(): void {
    $results = [
      ['severity' => 'info', 'message' => 'Skip'],
    ];

    $result = $this->builder->buildIssueListFromResults(
      $results,
      'All passed.',
      function (array $item): array {
        return [];
      }
    );

    $this->assertArrayHasKey('message', $result);
    $this->assertEquals('All passed.', $result['message']['#message']);
  }

  /**
   * Tests buildIssueListFromResults() passes custom filters.
   *
   * @covers ::buildIssueListFromResults
   */
  public function testBuildIssueListFromResultsWithCustomFilters(): void {
    $results = [
      ['severity' => 'warning', 'message' => 'Issue'],
    ];

    $filters = [
      'type' => ['label' => 'Type', 'attribute' => 'data-type'],
    ];

    $result = $this->builder->buildIssueListFromResults(
      $results,
      'OK.',
      function (array $item): array {
        return ['severity' => 'warning', 'label' => $item['message']];
      },
      $filters
    );

    $this->assertArrayHasKey('issues', $result);
    $this->assertArrayHasKey('#custom_filters', $result['issues']);
  }

  /**
   * BuildIssueCodeSnippet() tests.
   */

  /**
   * Tests buildIssueCodeSnippet() returns null when no file.
   *
   * @covers ::buildIssueCodeSnippet
   */
  public function testBuildIssueCodeSnippetReturnsNullWithoutFile(): void {
    $result = $this->builder->buildIssueCodeSnippet([]);

    $this->assertNull($result);
  }

  /**
   * Tests buildIssueCodeSnippet() returns null when no line.
   *
   * @covers ::buildIssueCodeSnippet
   */
  public function testBuildIssueCodeSnippetReturnsNullWithoutLine(): void {
    $result = $this->builder->buildIssueCodeSnippet(['file' => '/tmp/test.php']);

    $this->assertNull($result);
  }

  /**
   * Tests buildIssueCodeSnippet() returns null for non-existent file.
   *
   * @covers ::buildIssueCodeSnippet
   */
  public function testBuildIssueCodeSnippetReturnsNullForNonExistentFile(): void {
    $result = $this->builder->buildIssueCodeSnippet([
      'file' => '/nonexistent/path/file.php',
      'line' => 10,
    ]);

    $this->assertNull($result);
  }

  /**
   * CodeSnippet() tests.
   */

  /**
   * Tests codeSnippet() returns empty array for non-existent file.
   *
   * @covers ::codeSnippet
   */
  public function testCodeSnippetReturnsEmptyForNonExistentFile(): void {
    $result = $this->builder->codeSnippet('/nonexistent/file.php', 5);

    $this->assertEmpty($result);
  }

  /**
   * Tests codeSnippetFromStart() returns empty for non-existent file.
   *
   * @covers ::codeSnippetFromStart
   */
  public function testCodeSnippetFromStartReturnsEmptyForNonExistentFile(): void {
    $result = $this->builder->codeSnippetFromStart('/nonexistent/file.php');

    $this->assertEmpty($result);
  }

  /**
   * Tests codeSnippet() returns code block for existing file.
   *
   * @covers ::codeSnippet
   */
  public function testCodeSnippetReturnsCodeBlockForExistingFile(): void {
    // Use the builder's own source file as a real file for testing.
    $file = __FILE__;
    $result = $this->builder->codeSnippet($file, 1, 'warning', 2);

    $this->assertNotEmpty($result);
    $this->assertEquals('audit_code', $result['#theme']);
    $this->assertEquals(1, $result['#highlight_line']);
    $this->assertEquals('warning', $result['#severity']);
    $this->assertEquals('php', $result['#language']);
    $this->assertNotEmpty($result['#lines']);
  }

  /**
   * Tests codeSnippetFromStart() returns lines from start.
   *
   * @covers ::codeSnippetFromStart
   */
  public function testCodeSnippetFromStartReturnsLinesFromStart(): void {
    $file = __FILE__;
    $result = $this->builder->codeSnippetFromStart($file, 'error', 5);

    $this->assertNotEmpty($result);
    $this->assertEquals('audit_code', $result['#theme']);
    $this->assertCount(5, $result['#lines']);
    $this->assertEquals(1, $result['#lines'][0]['number']);
  }

  /**
   * GetFileContents() tests.
   */

  /**
   * Tests getFileContents() returns false for non-existent file.
   *
   * @covers ::getFileContents
   */
  public function testGetFileContentsReturnsFalseForNonExistentFile(): void {
    $method = new \ReflectionMethod($this->builder, 'getFileContents');

    $result = $method->invoke(
      $this->builder,
      '/nonexistent/path/file.php'
    );

    $this->assertFalse($result);
  }

  /**
   * Tests getFileContents() returns array of lines for existing file.
   *
   * @covers ::getFileContents
   */
  public function testGetFileContentsReturnsArrayForExistingFile(): void {
    $method = new \ReflectionMethod($this->builder, 'getFileContents');

    $result = $method->invoke($this->builder, __FILE__);

    $this->assertIsArray($result);
    $this->assertNotEmpty($result);
    // First line of this file is "<?php".
    $this->assertStringContainsString('<?php', $result[0]);
  }

  /**
   * Tests getFileContents() caches results for same file.
   *
   * @covers ::getFileContents
   */
  public function testGetFileContentsCachesResults(): void {
    $method = new \ReflectionMethod($this->builder, 'getFileContents');

    $first = $method->invoke($this->builder, __FILE__);
    $second = $method->invoke($this->builder, __FILE__);

    $this->assertSame($first, $second);
  }

  /**
   * Tests getFileContents() caches false for non-existent files.
   *
   * @covers ::getFileContents
   */
  public function testGetFileContentsCachesFalseForMissing(): void {
    $method = new \ReflectionMethod($this->builder, 'getFileContents');
    $path = '/nonexistent/cached/file.php';

    $first = $method->invoke($this->builder, $path);
    $second = $method->invoke($this->builder, $path);

    $this->assertFalse($first);
    $this->assertFalse($second);

    // Verify it's in the cache via the fileCache property.
    $prop = new \ReflectionProperty($this->builder, 'fileCache');
    $cache = $prop->getValue($this->builder);
    $this->assertArrayHasKey($path, $cache);
    $this->assertFalse($cache[$path]);
  }

  /**
   * Tests getFileContents() cache is cleared by clearFileCache().
   *
   * @covers ::getFileContents
   * @covers ::clearFileCache
   */
  public function testGetFileContentsCacheClearedByClearFileCache(): void {
    $method = new \ReflectionMethod($this->builder, 'getFileContents');
    $prop = new \ReflectionProperty($this->builder, 'fileCache');

    // Populate cache.
    $method->invoke($this->builder, __FILE__);
    $cache = $prop->getValue($this->builder);
    $this->assertNotEmpty($cache);

    // Clear cache.
    $this->builder->clearFileCache();
    $cache = $prop->getValue($this->builder);
    $this->assertEmpty($cache);
  }

}
