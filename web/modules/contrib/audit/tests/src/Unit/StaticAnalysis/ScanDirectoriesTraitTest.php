<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\StaticAnalysis;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use Drupal\audit_complexity\Plugin\AuditAnalyzer\ComplexityAnalyzer;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the scan directory resolution shared by the code-analysis analyzers.
 *
 * The trait is exercised through ComplexityAnalyzer, one of its users, against
 * a real directory tree created with a unique name under the docroot.
 *
 * @group audit
 */
#[Group('audit')]
class ScanDirectoriesTraitTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_complexity\Plugin\AuditAnalyzer\ComplexityAnalyzer
   */
  protected $analyzer;

  /**
   * Unique prefix of the directories created by the test.
   */
  protected string $prefix;

  /**
   * The working directory before the test.
   */
  protected string $originalCwd;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->prefix = 'zz_scan_' . uniqid();
    // Entries that exist relative to the working directory are returned as
    // given; run from a neutral directory so only the docroot and the project
    // root decide.
    $this->originalCwd = (string) getcwd();
    chdir(sys_get_temp_dir());
    $this->analyzer = new ComplexityAnalyzer([], 'complexity', [
      'id' => 'complexity',
      'label' => 'Code Complexity',
      'description' => 'Test',
      'menu_title' => 'Code Complexity',
      'weight' => 2,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    chdir($this->originalCwd);
    foreach ([DRUPAL_ROOT, dirname(DRUPAL_ROOT)] as $root) {
      foreach (glob($root . '/' . $this->prefix . '*') ?: [] as $path) {
        $this->removeTree($path);
      }
    }
    parent::tearDown();
  }

  /**
   * Removes a directory tree.
   *
   * @param string $path
   *   The directory to remove.
   */
  protected function removeTree(string $path): void {
    foreach (glob($path . '/*') ?: [] as $child) {
      is_dir($child) ? $this->removeTree($child) : unlink($child);
    }
    rmdir($path);
  }

  /**
   * Resolves the given scan_directories setting.
   *
   * @param string $setting
   *   The raw setting, one directory per line.
   *
   * @return array<int, string>
   *   The resolved paths.
   */
  protected function resolve(string $setting): array {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(fn(string $key) => $key === 'scan_directories' ? $setting : NULL);
    return $this->invokeProtectedMethod('getScanDirectories', [$config]);
  }

  /**
   * Tests a default-style web/ entry that exists under the project root.
   */
  public function testWebPrefixedEntryResolvesUnderProjectRoot(): void {
    $project_dir = dirname(DRUPAL_ROOT) . '/web/' . $this->prefix . '_a';
    mkdir($project_dir, 0777, TRUE);

    $this->assertSame([$project_dir], $this->resolve('web/' . $this->prefix . '_a'));
  }

  /**
   * Tests that web/x falls back to DRUPAL_ROOT/x when found nowhere else.
   *
   * With a docroot named web, DRUPAL_ROOT/x and <project>/web/x are the same
   * directory, so the fallback cannot be told apart from the project-root step.
   */
  public function testWebPrefixFallbackResolvesUnderDocroot(): void {
    if (basename(DRUPAL_ROOT) === 'web') {
      $this->markTestSkipped('The docroot is named web: the fallback is indistinguishable from the project-root lookup.');
    }
    $docroot_dir = DRUPAL_ROOT . '/' . $this->prefix . '_b';
    mkdir($docroot_dir, 0777, TRUE);

    $this->assertSame([$docroot_dir], $this->resolve('web/' . $this->prefix . '_b'));
  }

  /**
   * Tests that duplicates are returned once and the list is re-indexed.
   */
  public function testDuplicatesAreRemovedAndListReindexed(): void {
    $dir_a = DRUPAL_ROOT . '/' . $this->prefix . '_c';
    $dir_b = DRUPAL_ROOT . '/' . $this->prefix . '_d';
    mkdir($dir_a, 0777, TRUE);
    mkdir($dir_b, 0777, TRUE);

    $this->assertSame(
      [$dir_a, $dir_b],
      $this->resolve($this->prefix . "_c\n" . $this->prefix . "_c\n" . $this->prefix . '_d'),
    );
  }

  /**
   * Tests that blank lines and entries found nowhere are dropped.
   */
  public function testBlankAndMissingEntriesAreDropped(): void {
    $dir = DRUPAL_ROOT . '/' . $this->prefix . '_e';
    mkdir($dir, 0777, TRUE);

    $this->assertSame(
      [$dir],
      $this->resolve("\n" . $this->prefix . "_e\n\n" . $this->prefix . '_missing'),
    );
  }

  /**
   * Tests that an entry containing a parent reference is rejected.
   */
  public function testParentReferenceIsRejected(): void {
    $dir = DRUPAL_ROOT . '/' . $this->prefix . '_f';
    mkdir($dir, 0777, TRUE);

    $this->assertSame([], $this->resolve($this->prefix . '_f/../' . $this->prefix . '_f'));
  }

}
