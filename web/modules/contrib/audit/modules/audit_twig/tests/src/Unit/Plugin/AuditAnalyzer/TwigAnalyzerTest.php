<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_twig\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\StaticAnalysis\RuleOverrides;
use Drupal\audit_twig\Plugin\AuditAnalyzer\TwigAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for TwigAnalyzer plugin.
 *
 * Tests Twig template analysis including cache bubbling detection,
 * anti-pattern detection, field sync analysis, theme suggestions,
 * preprocess anti-patterns, and external library detection.
 *
 * @coversDefaultClass \Drupal\audit_twig\Plugin\AuditAnalyzer\TwigAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class TwigAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_twig\Plugin\AuditAnalyzer\TwigAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'twig',
      'label' => 'Twig Templates Audit',
      'description' => 'Analyzes Twig templates.',
      'menu_title' => 'Twig Templates',
      'output_directory' => 'twig',
      'weight' => 2,
    ];

    $this->analyzer = new TwigAnalyzer(
      [],
      'twig',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $this->componentBuilder->method('explanation')
      ->willReturnCallback(fn (array $parts): array => ['#theme' => 'audit_explanation', '#parts' => $parts]);

    // Set up string translation.
    $this->analyzer->setStringTranslation($this->getStringTranslationStub());

    // No audit.settings:rule_overrides unless a test sets them.
    $this->setProtectedProperty('ruleOverrides', RuleOverrides::fromString(''));
  }

  /**
   * Tests parseTemplateName with entity type only.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   */
  public function testParseTemplateNameEntityTypeOnly(): void {
    $info = ['entity_type' => NULL, 'bundle' => NULL, 'view_mode' => NULL];
    $this->invokeProtectedMethod('parseTemplateName', ['node', &$info]);
    $this->assertEquals('node', $info['entity_type']);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNull($info['bundle']);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNull($info['view_mode']);
  }

  /**
   * Tests parseTemplateName with entity type and bundle.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   */
  public function testParseTemplateNameWithBundle(): void {
    $info = ['entity_type' => NULL, 'bundle' => NULL, 'view_mode' => NULL];
    $this->invokeProtectedMethod('parseTemplateName', ['node--article', &$info]);
    $this->assertEquals('node', $info['entity_type']);
    $this->assertEquals('article', $info['bundle']);
    $this->assertEquals('default', $info['view_mode']);
  }

  /**
   * Tests parseTemplateName with entity type, bundle, and view mode.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   */
  public function testParseTemplateNameWithBundleAndViewMode(): void {
    $info = ['entity_type' => NULL, 'bundle' => NULL, 'view_mode' => NULL];
    $this->invokeProtectedMethod('parseTemplateName', ['node--article--teaser', &$info]);
    $this->assertEquals('node', $info['entity_type']);
    $this->assertEquals('article', $info['bundle']);
    $this->assertEquals('teaser', $info['view_mode']);
  }

  /**
   * Tests parseTemplateName restores the "_" of machine names.
   *
   * @covers ::parseTemplateName
   * @covers ::isViewMode
   */
  public function testParseTemplateNameRestoresMachineNames(): void {
    $info = ['entity_type' => NULL, 'bundle' => NULL, 'view_mode' => NULL];
    $this->invokeProtectedMethod('parseTemplateName', ['taxonomy-term--podcast-episode--teaser-embedded', &$info]);
    $this->assertSame('taxonomy_term', $info['entity_type']);
    $this->assertSame('podcast_episode', $info['bundle']);
    $this->assertSame('teaser_embedded', $info['view_mode']);

    $info = ['entity_type' => NULL, 'bundle' => NULL, 'view_mode' => NULL];
    $this->invokeProtectedMethod('parseTemplateName', ['node--search-result', &$info]);
    $this->assertNull($info['bundle']);
    $this->assertSame('search_result', $info['view_mode']);
  }

  /**
   * Tests getViewModeFields uses the default display for a disabled one.
   *
   * @covers ::getViewModeFields
   */
  public function testGetViewModeFieldsDisabledDisplayFallsBackToDefault(): void {
    $display = function (bool $status, array $content): ImmutableConfig {
      $config = $this->createMock(ImmutableConfig::class);
      $config->method('isNew')->willReturn(FALSE);
      $config->method('get')->willReturnMap([['status', $status], ['content', $content]]);
      return $config;
    };
    $displays = [
      'core.entity_view_display.node.article.card' => $display(FALSE, ['field_card' => []]),
      'core.entity_view_display.node.article.default' => $display(TRUE, ['field_default' => []]),
    ];
    $this->configFactory->method('get')
      ->willReturnCallback(fn(string $name): ImmutableConfig => $displays[$name]);

    $this->assertSame(['field_default'], $this->invokeProtectedMethod('getViewModeFields', ['node', 'article', 'card']));
  }

  /**
   * Tests parseTemplateName with view mode instead of bundle.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   */
  public function testParseTemplateNameWithViewModeOnly(): void {
    $info = ['entity_type' => NULL, 'bundle' => NULL, 'view_mode' => NULL];
    $this->invokeProtectedMethod('parseTemplateName', ['node--teaser', &$info]);
    $this->assertEquals('node', $info['entity_type']);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNull($info['bundle']);
    $this->assertEquals('teaser', $info['view_mode']);
  }

  /**
   * Tests parseTemplateName with invalid entity type.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   */
  public function testParseTemplateNameInvalidEntityType(): void {
    $info = ['entity_type' => NULL, 'bundle' => NULL, 'view_mode' => NULL];
    $this->invokeProtectedMethod('parseTemplateName', ['page', &$info]);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNull($info['entity_type']);
  }

  /**
   * Tests parseTemplateName with empty filename.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   */
  public function testParseTemplateNameEmptyFilename(): void {
    $info = ['entity_type' => NULL, 'bundle' => NULL, 'view_mode' => NULL];
    $this->invokeProtectedMethod('parseTemplateName', ['', &$info]);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNull($info['entity_type']);
  }

  /**
   * Tests parseTemplateName with taxonomy-term.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   */
  public function testParseTemplateNameTaxonomyTerm(): void {
    $info = ['entity_type' => NULL, 'bundle' => NULL, 'view_mode' => NULL];
    $this->invokeProtectedMethod('parseTemplateName', ['taxonomy-term--tags', &$info]);
    $this->assertEquals('taxonomy_term', $info['entity_type']);
    $this->assertEquals('tags', $info['bundle']);
  }

  /**
   * Tests normalizeEntityType with known mappings.
   *
   * @covers ::normalizeEntityType
   * @dataProvider normalizeEntityTypeProvider
   */
  #[DataProvider('normalizeEntityTypeProvider')]
  public function testNormalizeEntityType(string $input, string $expected): void {
    $result = $this->invokeProtectedMethod('normalizeEntityType', [$input]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testNormalizeEntityType.
   *
   * @return array<string, array{string, string}>
   *   Test cases.
   */
  public static function normalizeEntityTypeProvider(): array {
    return [
      'node' => ['node', 'node'],
      'taxonomy-term' => ['taxonomy-term', 'taxonomy_term'],
      'block' => ['block', 'block_content'],
      'block-content' => ['block-content', 'block_content'],
      'paragraph' => ['paragraph', 'paragraph'],
      'media' => ['media', 'media'],
      'user' => ['user', 'user'],
      'comment' => ['comment', 'comment'],
      'field' => ['field', 'field'],
      'unknown-type' => ['unknown-type', 'unknown_type'],
    ];
  }

  /**
   * Tests isValidEntityType with valid types.
   *
   * @covers ::isValidEntityType
   * @dataProvider validEntityTypeProvider
   */
  #[DataProvider('validEntityTypeProvider')]
  public function testIsValidEntityType(string $type, bool $expected): void {
    $result = $this->invokeProtectedMethod('isValidEntityType', [$type]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testIsValidEntityType.
   *
   * @return array<string, array{string, bool}>
   *   Test cases.
   */
  public static function validEntityTypeProvider(): array {
    return [
      'node' => ['node', TRUE],
      'taxonomy_term' => ['taxonomy_term', TRUE],
      'block_content' => ['block_content', TRUE],
      'paragraph' => ['paragraph', TRUE],
      'media' => ['media', TRUE],
      'user' => ['user', TRUE],
      'comment' => ['comment', TRUE],
      'invalid' => ['webform', FALSE],
      'unknown' => ['custom_entity', FALSE],
    ];
  }

  /**
   * Tests isViewMode with common view modes.
   *
   * @covers ::isViewMode
   * @dataProvider viewModeProvider
   */
  #[DataProvider('viewModeProvider')]
  public function testIsViewMode(string $name, bool $expected): void {
    $result = $this->invokeProtectedMethod('isViewMode', [$name]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testIsViewMode.
   *
   * @return array<string, array{string, bool}>
   *   Test cases.
   */
  public static function viewModeProvider(): array {
    return [
      'default' => ['default', TRUE],
      'full' => ['full', TRUE],
      'teaser' => ['teaser', TRUE],
      'search_result' => ['search_result', TRUE],
      'card' => ['card', TRUE],
      'article' => ['article', FALSE],
      'page' => ['page', FALSE],
      'custom_bundle' => ['my_bundle', FALSE],
    ];
  }

  /**
   * Tests analyzeContentUsage with full content render.
   *
   * @covers ::analyzeContentUsage
   * @covers ::detectCommentedContent
   * @covers ::detectContentVariableUsage
   * @covers ::detectSingleLineCommentedContent
   * @covers ::detectMultilineCommentedContent
   */
  public function testAnalyzeContentUsageFullContent(): void {
    $content = '<div>{{ content }}</div>';
    $info = [];
    $this->invokeProtectedMethod('analyzeContentUsage', [$content, &$info]);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertTrue($info['uses_full_content']);
    $this->assertFalse($info['content_is_commented']);
  }

  /**
   * Tests analyzeContentUsage with content|without().
   *
   * @covers ::analyzeContentUsage
   * @covers ::detectCommentedContent
   * @covers ::detectSingleLineCommentedContent
   * @covers ::detectMultilineCommentedContent
   * @covers ::detectContentVariableUsage
   */
  public function testAnalyzeContentUsageWithout(): void {
    $content = '<div>{{ content|without(\'field_image\', \'field_tags\') }}</div>';
    $info = [
      'uses_full_content' => FALSE,
      'uses_content_without' => FALSE,
      'uses_individual_fields' => FALSE,
      'fields_in_without' => [],
    ];
    $this->invokeProtectedMethod('analyzeContentUsage', [$content, &$info]);
    // @phpstan-ignore method.impossibleType
    $this->assertTrue($info['uses_full_content']);
    // @phpstan-ignore method.impossibleType
    $this->assertTrue($info['uses_content_without']);
    // The regex captures field names from within the without() clause.
    $this->assertNotEmpty($info['fields_in_without']);
  }

  /**
   * Tests that a template passing content to another one renders it.
   *
   * @covers ::passesContentToTemplate
   * @dataProvider passesContentToTemplateProvider
   */
  #[DataProvider('passesContentToTemplateProvider')]
  public function testPassesContentToTemplate(string $template, bool $expected): void {
    $this->assertSame($expected, $this->invokeProtectedMethod('passesContentToTemplate', [$template]));
  }

  /**
   * Data provider for testPassesContentToTemplate.
   *
   * @return array<string, array{string, bool}>
   *   The template and whether it passes content on.
   */
  public static function passesContentToTemplateProvider(): array {
    return [
      'component include' => ['{% include "radix:comment" %}', TRUE],
      'include with variables' => ["{% include 'card.html.twig' with { title: label } %}", TRUE],
      'include only' => ["{% include 'card.html.twig' with { title: label } only %}", FALSE],
      'include only with content' => ["{% include 'card.html.twig' with { body: content } only %}", TRUE],
      'include only with a content key' => ["{% include 'card.html.twig' with { content: body } only %}", FALSE],
      'include only with filtered content' => [
        "{%- include 'card' with { body: content|without('links') } only -%}",
        TRUE,
      ],
      'embed' => ["{% embed 'mytheme:card' %}{% block body %}x{% endblock %}{% endembed %}", TRUE],
      'extends' => ["{% extends 'node.html.twig' %}", TRUE],
      'include function' => ["{{ include('card.html.twig') }}", TRUE],
      'include function without context' => [
        "{{ include('card.html.twig', { title: label }, with_context = false) }}",
        FALSE,
      ],
      'include function with false' => ["{{ include('card.html.twig', { title: label }, false) }}", FALSE],
      'include function with content' => ["{{ include('card.html.twig', { body: content }, false) }}", TRUE],
      'no other template' => ['<div>{{ label }}</div>', FALSE],
    ];
  }

  /**
   * Tests that documentation does not flag a template passing content on.
   *
   * @covers ::analyzeContentUsage
   * @covers ::checkDocumentedContentNotUsed
   */
  public function testDocumentedContentPassedToComponent(): void {
    $content = "{#\n/**\n * Available variables:\n * - {{ content }}: Items for the content.\n */\n#}\n{% include \"radix:comment\" %}\n";
    /** @var array<string, mixed> $info */
    $info = ['uses_full_content' => FALSE, 'uses_individual_fields' => FALSE];
    $this->invokeProtectedMethod('analyzeContentUsage', [$content, &$info]);

    $this->assertTrue($info['content_in_documentation']);
    $this->assertTrue($info['uses_full_content']);
    $this->assertNull($this->invokeProtectedMethod('checkDocumentedContentNotUsed', ['comment.html.twig', $info]));
  }

  /**
   * Tests analyzeContentUsage with content|cache_metadata.
   *
   * @covers ::analyzeContentUsage
   * @covers ::detectCommentedContent
   * @covers ::detectSingleLineCommentedContent
   * @covers ::detectMultilineCommentedContent
   * @covers ::detectContentVariableUsage
   */
  public function testAnalyzeContentUsageCacheMetadata(): void {
    $content = '{{ content|cache_metadata }}{{ content.field_image }}';
    $info = [];
    $this->invokeProtectedMethod('analyzeContentUsage', [$content, &$info]);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertTrue($info['uses_full_content']);
    $this->assertTrue($info['uses_cache_metadata']);
    $this->assertTrue($info['uses_individual_fields']);
  }

  /**
   * Tests analyzeContentUsage with individual fields only.
   *
   * @covers ::analyzeContentUsage
   * @covers ::detectCommentedContent
   * @covers ::detectSingleLineCommentedContent
   * @covers ::detectMultilineCommentedContent
   * @covers ::detectContentVariableUsage
   */
  public function testAnalyzeContentUsageIndividualFieldsOnly(): void {
    $content = '<div>{{ content.field_image }}</div>';
    $info = [
      'uses_full_content' => FALSE,
      'uses_content_without' => FALSE,
      'uses_individual_fields' => FALSE,
      'fields_in_without' => [],
    ];
    $this->invokeProtectedMethod('analyzeContentUsage', [$content, &$info]);
    // @phpstan-ignore method.impossibleType
    $this->assertFalse($info['uses_full_content']);
    // @phpstan-ignore method.impossibleType
    $this->assertTrue($info['uses_individual_fields']);
  }

  /**
   * Tests analyzeContentUsage with single-line commented content.
   *
   * @covers ::analyzeContentUsage
   * @covers ::detectCommentedContent
   * @covers ::detectSingleLineCommentedContent
   * @covers ::detectContentVariableUsage
   */
  public function testAnalyzeContentUsageCommentedSingleLine(): void {
    $content = "{# {{ content }} #}\n{{ content.field_image }}";
    $info = [];
    $this->invokeProtectedMethod('analyzeContentUsage', [$content, &$info]);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertTrue($info['content_is_commented']);
    $this->assertEquals(1, $info['content_commented_line']);
  }

  /**
   * Tests analyzeContentUsage with shorthand commented content.
   *
   * @covers ::analyzeContentUsage
   * @covers ::detectCommentedContent
   * @covers ::detectSingleLineCommentedContent
   * @covers ::detectContentVariableUsage
   */
  public function testAnalyzeContentUsageCommentedShorthand(): void {
    $content = "{#{ content }#}\n{{ content.field_image }}";
    $info = [];
    $this->invokeProtectedMethod('analyzeContentUsage', [$content, &$info]);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertTrue($info['content_is_commented']);
  }

  /**
   * Tests analyzeContentUsage with multiline commented content.
   *
   * @covers ::analyzeContentUsage
   * @covers ::detectCommentedContent
   * @covers ::detectSingleLineCommentedContent
   * @covers ::detectMultilineCommentedContent
   * @covers ::detectContentVariableUsage
   */
  public function testAnalyzeContentUsageMultilineComment(): void {
    $content = "<div>\n{#\n  {{ content }}\n#}\n{{ content.field_image }}";
    $info = [];
    $this->invokeProtectedMethod('analyzeContentUsage', [$content, &$info]);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertTrue($info['content_is_commented']);
    $this->assertEquals(2, $info['content_commented_line']);
  }

  /**
   * Tests detectMultilineCommentedContent with documentation comment.
   *
   * @covers ::detectMultilineCommentedContent
   */
  public function testDetectMultilineCommentedContentDocumentation(): void {
    // Comment starts on line 1 = documentation.
    $content = "{#\n * @file\n * {{ content }}\n#}\n<div>{{ content.field_image }}</div>";
    $info = [
      'content_is_commented' => FALSE,
      'content_commented_line' => NULL,
      'content_in_documentation' => FALSE,
    ];
    $this->invokeProtectedMethod('detectMultilineCommentedContent', [$content, &$info]);
    // @phpstan-ignore method.impossibleType
    $this->assertTrue($info['content_in_documentation']);
    // @phpstan-ignore method.impossibleType
    $this->assertFalse($info['content_is_commented']);
  }

  /**
   * Tests extractFieldsUsed with various patterns.
   *
   * @covers ::extractFieldsUsed
   */
  public function testExtractFieldsUsed(): void {
    $content = '{{ content.field_image }}{{ content.field_tags }}';
    $info = ['fields_used' => []];
    $this->invokeProtectedMethod('extractFieldsUsed', [$content, &$info]);
    $this->assertContains('field_image', $info['fields_used']);
    $this->assertContains('field_tags', $info['fields_used']);
  }

  /**
   * Tests extractFieldsUsed filters out common Drupal variables.
   *
   * @covers ::extractFieldsUsed
   */
  public function testExtractFieldsUsedFiltersCommonVariables(): void {
    $content = '{{ content.attributes }}{{ content.title }}{{ content.field_body }}';
    $info = ['fields_used' => []];
    $this->invokeProtectedMethod('extractFieldsUsed', [$content, &$info]);
    $this->assertContains('field_body', $info['fields_used']);
    $this->assertNotContains('attributes', $info['fields_used']);
    $this->assertNotContains('title', $info['fields_used']);
  }

  /**
   * Tests extractFieldsUsed with direct field variables.
   *
   * @covers ::extractFieldsUsed
   */
  public function testExtractFieldsUsedDirectFieldVars(): void {
    $content = '{{ field_image }}{{ some_variable }}';
    $info = ['fields_used' => []];
    $this->invokeProtectedMethod('extractFieldsUsed', [$content, &$info]);
    $this->assertContains('field_image', $info['fields_used']);
    $this->assertNotContains('some_variable', $info['fields_used']);
  }

  /**
   * Tests extractFieldsUsed ignores fields inside comments.
   *
   * @covers ::extractFieldsUsed
   */
  public function testExtractFieldsUsedIgnoresComments(): void {
    $content = '{# {{ content.field_old }} #}{{ content.field_new }}';
    $info = ['fields_used' => []];
    $this->invokeProtectedMethod('extractFieldsUsed', [$content, &$info]);
    $this->assertContains('field_new', $info['fields_used']);
    $this->assertNotContains('field_old', $info['fields_used']);
  }

  /**
   * Tests detectAntiPatterns detects kint() in templates.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsKint(): void {
    $content = "<div>\n{{ kint(content) }}\n</div>";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $kint_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'KINT_IN_TWIG'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($kint_patterns);
  }

  /**
   * Tests that kint() inside a Twig comment is not reported.
   *
   * Commented-out debug code such as {# {{ kint(node) }} #} must not trigger a
   * false-positive.
   *
   * @covers ::detectAntiPatterns
   * @covers ::stripComments
   */
  public function testDetectAntiPatternsKintInCommentIsIgnored(): void {
    $content = "<div>\n{# {{ kint(content) }} #}\n</div>";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $kint_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'KINT_IN_TWIG'
    );
    $this->assertEmpty($kint_patterns);
  }

  /**
   * Tests that kint() in a multiline comment is not reported.
   *
   * @covers ::detectAntiPatterns
   * @covers ::stripComments
   */
  public function testDetectAntiPatternsKintInMultilineCommentIsIgnored(): void {
    $content = "<div>\n{#\n  Debug helper:\n  {{ kint(content) }}\n#}\n</div>";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $kint_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'KINT_IN_TWIG'
    );
    $this->assertEmpty($kint_patterns);
  }

  /**
   * Tests that real kint() is still detected when a comment is also present.
   *
   * Masking comments must not hide actual debug code elsewhere on the line or
   * shift the reported line number.
   *
   * @covers ::detectAntiPatterns
   * @covers ::stripComments
   */
  public function testDetectAntiPatternsKintWithCommentStillDetected(): void {
    $content = "<div>\n{# old debug #}\n{{ kint(content) }}\n</div>";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $kint_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'KINT_IN_TWIG'
    );
    $this->assertCount(1, $kint_patterns);
    // The line number must remain accurate (3rd line, 1-indexed).
    // @phpstan-ignore offsetAccess.nonOffsetAccessible
    $this->assertSame(3, reset($kint_patterns)['line']);
  }

  /**
   * Tests that kint() in a file header docblock is not reported.
   *
   * Drupal templates open with a {# /** ... *\/ #} header where each line
   * starts with '*'. A kint() example documented there must not be flagged.
   *
   * @covers ::detectAntiPatterns
   * @covers ::stripComments
   */
  public function testDetectAntiPatternsKintInHeaderDocblockIsIgnored(): void {
    $content = "{#\n/**\n * @file\n * Theme override.\n *\n * Use kint: {{ kint(content) }}\n */\n#}\n<div>{{ content }}</div>";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $kint_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'KINT_IN_TWIG'
    );
    $this->assertEmpty($kint_patterns);
  }

  /**
   * Tests that a docblock line starting with '*' is skipped.
   *
   * Guards header comment lines even when the surrounding comment block cannot
   * be masked (e.g. an unclosed block). Their first non-whitespace character is
   * always '*'.
   *
   * @covers ::detectAntiPatterns
   */
  public function testDetectAntiPatternsAsteriskCommentLineIsIgnored(): void {
    $content = " * Use kint: {{ kint(content) }}";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $kint_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'KINT_IN_TWIG'
    );
    $this->assertEmpty($kint_patterns);
  }

  /**
   * Tests detectAntiPatterns detects dump() in templates.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsDump(): void {
    $content = "{{ dump(content) }}";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $dump_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'DUMP_IN_TWIG'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($dump_patterns);
  }

  /**
   * Tests detectAntiPatterns detects drupal_render().
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsDrupalRender(): void {
    $content = "{{ drupal_render(content.field_name) }}";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $render_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'DRUPAL_RENDER_IN_TWIG'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($render_patterns);
  }

  /**
   * Tests detectAntiPatterns detects database queries.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsDatabaseQuery(): void {
    $content = '{{ \Drupal::database() }}';
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $db_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'DB_QUERY_IN_TWIG'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($db_patterns);
  }

  /**
   * Tests detectAntiPatterns detects render array drilling.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsRenderArrayDrilling(): void {
    $content = "{{ content.field_name[0]['#markup'] }}";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $drill_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'RENDER_ARRAY_DRILLING'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($drill_patterns);
  }

  /**
   * Tests detectAntiPatterns detects |raw on field values.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsRawFieldValue(): void {
    $content = "{{ node.body.value|raw }}";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $raw_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'RAW_FILTER_FIELD_VALUE'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($raw_patterns);
  }

  /**
   * Tests detectAntiPatterns detects file_url() with simple .entity.uri chain.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsFileUrlEntityChain(): void {
    $content = "{{ file_url(node.field_image.entity.uri.value) }}";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $matches = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'FILE_URL_ENTITY_CHAIN'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($matches);
  }

  /**
   * Tests detectAntiPatterns detects file_url() with render array drilling.
   *
   * Covers cases where the variable does not start with
   * node|entity|paragraph|media, e.g. drilling through item.content['#media'].
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsFileUrlRenderArrayDrillingChain(): void {
    $content = "{{ file_url(item.content['#media'].field_media_document.entity.uri.value) }}";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $matches = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'FILE_URL_ENTITY_CHAIN'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($matches);
  }

  /**
   * Tests detectAntiPatterns flags file_url() with a simple variable arg.
   *
   * `file_url(icon_path)` does not trigger the .entity. chain rule, but the
   * generic in-template rule should still surface it as a review notice.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsFileUrlSimpleVariableInTemplate(): void {
    $content = '<img src="{{ file_url(icon_path) }}" />';
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $in_template = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'FILE_URL_IN_TEMPLATE'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($in_template);

    // Mutual exclusion: the .entity. chain rule must NOT fire on this case.
    $entity_chain = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'FILE_URL_ENTITY_CHAIN'
    );
    $this->assertEmpty($entity_chain);
  }

  /**
   * Tests file_url() with a literal path is also flagged in-template.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsFileUrlLiteralPathInTemplate(): void {
    $content = "{{ file_url('public://logo.png') }}";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $in_template = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'FILE_URL_IN_TEMPLATE'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($in_template);
  }

  /**
   * Tests the .entity. chain rule and in-template rule are mutually exclusive.
   *
   * When file_url() carries a .entity.uri chain, only the more specific
   * FILE_URL_ENTITY_CHAIN rule should fire - not the generic notice too.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsFileUrlEntityChainExcludesGenericRule(): void {
    $content = "{{ file_url(item.content['#media'].field_media_document.entity.uri.value) }}";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $entity_chain = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'FILE_URL_ENTITY_CHAIN'
    );
    $in_template = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'FILE_URL_IN_TEMPLATE'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($entity_chain);
    $this->assertEmpty($in_template);
  }

  /**
   * Tests detectAntiPatterns detects inline CSS.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsInlineCss(): void {
    $content = "<style>body { color: red; }</style>";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $css_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'INLINE_CSS_IN_TWIG'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($css_patterns);
  }

  /**
   * Tests detectAntiPatterns skips inline CSS for email templates.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsSkipsInlineCssForEmail(): void {
    $content = "<style>body { color: red; }</style>";
    $info = ['file' => 'simplenews-newsletter.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $css_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'INLINE_CSS_IN_TWIG'
    );
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($css_patterns);
  }

  /**
   * Tests detectAntiPatterns detects inline JS.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsInlineJs(): void {
    $content = "<script>alert('test');</script>";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $js_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'INLINE_JS_IN_TWIG'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($js_patterns);
  }

  /**
   * Tests inline JS detection skips JSON-LD.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsSkipsJsonLd(): void {
    $content = '<script type="application/ld+json">{}</script>';
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $js_patterns = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'INLINE_JS_IN_TWIG'
    );
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($js_patterns);
  }

  /**
   * Tests shouldSkipFile with no exclusions.
   *
   * @covers ::shouldSkipFile
   */
  public function testShouldSkipFileNoExclusions(): void {
    $result = $this->invokeProtectedMethod('shouldSkipFile', [
      'test.html.twig',
      ['file_exclude' => []],
    ]);
    $this->assertFalse($result);
  }

  /**
   * Tests shouldSkipFile with matching exclusion.
   *
   * @covers ::shouldSkipFile
   */
  public function testShouldSkipFileMatching(): void {
    $result = $this->invokeProtectedMethod('shouldSkipFile', [
      'simplenews-newsletter.html.twig',
      ['file_exclude' => ['simplenews-']],
    ]);
    $this->assertTrue($result);
  }

  /**
   * Tests shouldSkipFile with no file_exclude key.
   *
   * @covers ::shouldSkipFile
   */
  public function testShouldSkipFileNoKey(): void {
    $result = $this->invokeProtectedMethod('shouldSkipFile', [
      'test.html.twig',
      [],
    ]);
    $this->assertFalse($result);
  }

  /**
   * Tests shouldSkipContent with no exclusions.
   *
   * @covers ::shouldSkipContent
   */
  public function testShouldSkipContentNoExclusions(): void {
    $result = $this->invokeProtectedMethod('shouldSkipContent', [
      '{{ variable|t }}',
      ['exclude' => []],
    ]);
    $this->assertFalse($result);
  }

  /**
   * Tests shouldSkipContent with matching exclusion.
   *
   * @covers ::shouldSkipContent
   */
  public function testShouldSkipContentMatching(): void {
    $result = $this->invokeProtectedMethod('shouldSkipContent', [
      '{{ "Hello"|t }}',
      ['exclude' => ['"', "'"]],
    ]);
    $this->assertTrue($result);
  }

  /**
   * Tests shouldSkipContent with no exclude key.
   *
   * @covers ::shouldSkipContent
   */
  public function testShouldSkipContentNoKey(): void {
    $result = $this->invokeProtectedMethod('shouldSkipContent', [
      '{{ variable|t }}',
      [],
    ]);
    $this->assertFalse($result);
  }

  /**
   * Tests detectMissingDocumentation with no comment.
   *
   * @covers ::detectMissingDocumentation
   */
  public function testDetectMissingDocumentationNoComment(): void {
    $content = '<div>{{ content }}</div>';
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectMissingDocumentation', [$content, &$info]);

    $doc_issues = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'MISSING_TEMPLATE_DOCUMENTATION'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($doc_issues);
  }

  /**
   * Tests detectMissingDocumentation with proper documentation.
   *
   * @covers ::detectMissingDocumentation
   */
  public function testDetectMissingDocumentationProperDocs(): void {
    $content = "{#\n * @file\n * Template for article display.\n * \n * Available variables:\n * - content: The render array.\n#}\n<div>{{ content }}</div>";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectMissingDocumentation', [$content, &$info]);

    $doc_issues = array_filter(
      $info['anti_patterns'],
      fn($p) => in_array($p['code'], [
        'MISSING_TEMPLATE_DOCUMENTATION',
        'INCOMPLETE_TEMPLATE_DOCUMENTATION',
      ])
    );
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($doc_issues);
  }

  /**
   * Tests detectMissingDocumentation with incomplete docs.
   *
   * @covers ::detectMissingDocumentation
   */
  public function testDetectMissingDocumentationIncomplete(): void {
    $content = "{# Brief #}\n<div>{{ content }}</div>";
    $info = ['file' => 'test.html.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectMissingDocumentation', [$content, &$info]);

    $doc_issues = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'INCOMPLETE_TEMPLATE_DOCUMENTATION'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($doc_issues);
  }

  /**
   * Tests detectMissingDocumentation skips Storybook files.
   *
   * @covers ::detectMissingDocumentation
   */
  public function testDetectMissingDocumentationSkipsStorybook(): void {
    $content = '<div>{{ content }}</div>';
    $info = ['file' => 'button.stories.twig', 'anti_patterns' => []];
    $this->invokeProtectedMethod('detectMissingDocumentation', [$content, &$info]);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($info['anti_patterns']);
  }

  /**
   * Tests detectNplusOneInLoops with dangerous function.
   *
   * @covers ::detectNplusOneInLoops
   */
  public function testDetectNplusOneInLoops(): void {
    $content = "{% for item in items %}\n{{ drupal_entity('node', item.id) }}\n{% endfor %}";
    $lines = explode("\n", $content);
    $info = ['anti_patterns' => []];
    $this->invokeProtectedMethod('detectNplusOneInLoops', [$content, $lines, &$info]);

    $n1_issues = array_filter(
      $info['anti_patterns'],
      fn($p) => $p['code'] === 'N_PLUS_ONE_IN_LOOP'
    );
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($n1_issues);
  }

  /**
   * Tests detectNplusOneInLoops with no dangerous functions.
   *
   * @covers ::detectNplusOneInLoops
   */
  public function testDetectNplusOneInLoopsClean(): void {
    $content = "{% for item in items %}\n{{ item.title }}\n{% endfor %}";
    $lines = explode("\n", $content);
    $info = ['anti_patterns' => []];
    $this->invokeProtectedMethod('detectNplusOneInLoops', [$content, $lines, &$info]);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($info['anti_patterns']);
  }

  /**
   * Tests detectNplusOneInLoops with drupal_view in loop.
   *
   * @covers ::detectNplusOneInLoops
   */
  public function testDetectNplusOneInLoopsDrupalView(): void {
    $content = "{% for item in items %}{{ drupal_view('my_view', 'page') }}{% endfor %}";
    $lines = explode("\n", $content);
    $info = ['anti_patterns' => []];
    $this->invokeProtectedMethod('detectNplusOneInLoops', [$content, $lines, &$info]);
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($info['anti_patterns']);
  }

  /**
   * Tests extractCodeContext returns correct context lines.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContext(): void {
    $lines = ['line1', 'line2', 'line3', 'line4', 'line5'];
    $result = $this->invokeProtectedMethod('extractCodeContext', [$lines, 3, 1]);

    $this->assertEquals(3, $result['highlight_line']);
    $this->assertCount(3, $result['lines']);
    $this->assertEquals(2, $result['lines'][0]['number']);
    $this->assertEquals('line2', $result['lines'][0]['content']);
    $this->assertTrue($result['lines'][1]['is_highlight']);
  }

  /**
   * Tests extractCodeContext at start of file.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContextAtStart(): void {
    $lines = ['line1', 'line2', 'line3'];
    $result = $this->invokeProtectedMethod('extractCodeContext', [$lines, 1, 2]);

    $this->assertEquals(1, $result['highlight_line']);
    $this->assertCount(3, $result['lines']);
    $this->assertTrue($result['lines'][0]['is_highlight']);
  }

  /**
   * Tests extractCodeContext at end of file.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContextAtEnd(): void {
    $lines = ['line1', 'line2', 'line3'];
    $result = $this->invokeProtectedMethod('extractCodeContext', [$lines, 3, 2]);

    $this->assertEquals(3, $result['highlight_line']);
    $this->assertTrue($result['lines'][count($result['lines']) - 1]['is_highlight']);
  }

  /**
   * Tests analyzeCacheBubbling with no entity templates.
   *
   * @covers ::analyzeCacheBubbling
   * @covers ::analyzeCacheBubblingTemplate
   */
  public function testAnalyzeCacheBubblingNoEntityTemplates(): void {
    $templates = [
      'page.html.twig' => [
        'entity_type' => NULL,
        'uses_full_content' => FALSE,
        'uses_individual_fields' => FALSE,
        'fields_used' => [],
      ],
    ];
    $result = $this->invokeProtectedMethod('analyzeCacheBubbling', [$templates]);
    $this->assertEmpty($result['results']);
    $this->assertEquals(0, $result['stats']['without_content']);
  }

  /**
   * Tests analyzeCacheBubbling with healthy entity template.
   *
   * @covers ::analyzeCacheBubbling
   * @covers ::analyzeCacheBubblingTemplate
   * @covers ::checkCommentedContentRender
   * @covers ::checkDocumentedContentNotUsed
   * @covers ::checkMissingContentRender
   */
  public function testAnalyzeCacheBubblingHealthy(): void {
    $templates = [
      'node--article.html.twig' => [
        'entity_type' => 'node',
        'bundle' => 'article',
        'view_mode' => 'default',
        'filename' => 'node--article',
        'uses_full_content' => TRUE,
        'uses_content_without' => FALSE,
        'uses_individual_fields' => TRUE,
        'fields_used' => ['field_image'],
        'content_is_commented' => FALSE,
        'content_in_documentation' => FALSE,
      ],
    ];
    $result = $this->invokeProtectedMethod('analyzeCacheBubbling', [$templates]);
    $this->assertEmpty($result['results']);
    $this->assertEquals(1, $result['stats']['with_content']);
  }

  /**
   * Tests analyzeCacheBubbling with missing content render.
   *
   * @covers ::analyzeCacheBubbling
   * @covers ::analyzeCacheBubblingTemplate
   * @covers ::checkCommentedContentRender
   * @covers ::checkDocumentedContentNotUsed
   * @covers ::checkMissingContentRender
   */
  public function testAnalyzeCacheBubblingMissingContent(): void {
    $templates = [
      'node--article.html.twig' => [
        'entity_type' => 'node',
        'bundle' => 'article',
        'view_mode' => 'default',
        'filename' => 'node--article',
        'uses_full_content' => FALSE,
        'uses_content_without' => FALSE,
        'uses_individual_fields' => TRUE,
        'fields_used' => ['field_image'],
        'content_is_commented' => FALSE,
        'content_in_documentation' => FALSE,
      ],
    ];
    $result = $this->invokeProtectedMethod('analyzeCacheBubbling', [$templates]);
    $this->assertNotEmpty($result['results']);
    $this->assertEquals(1, $result['stats']['without_content']);
  }

  /**
   * Tests analyzeCacheBubbling with commented-out content.
   *
   * @covers ::analyzeCacheBubbling
   * @covers ::analyzeCacheBubblingTemplate
   * @covers ::checkCommentedContentRender
   */
  public function testAnalyzeCacheBubblingCommented(): void {
    $templates = [
      'node--article.html.twig' => [
        'entity_type' => 'node',
        'bundle' => 'article',
        'view_mode' => 'default',
        'filename' => 'node--article',
        'uses_full_content' => FALSE,
        'uses_content_without' => FALSE,
        'uses_individual_fields' => TRUE,
        'fields_used' => ['field_image'],
        'content_is_commented' => TRUE,
        'content_commented_line' => 5,
        'content_in_documentation' => FALSE,
      ],
    ];
    $result = $this->invokeProtectedMethod('analyzeCacheBubbling', [$templates]);
    $this->assertNotEmpty($result['results']);
    $this->assertEquals(1, $result['stats']['commented_content']);
  }

  /**
   * Tests analyzeAntiPatterns with clean templates.
   *
   * @covers ::analyzeAntiPatterns
   */
  public function testAnalyzeAntiPatternsClean(): void {
    $templates = [
      'test.html.twig' => [
        'anti_patterns' => [],
      ],
    ];
    $result = $this->invokeProtectedMethod('analyzeAntiPatterns', [$templates]);
    $this->assertEmpty($result['results']);
    $this->assertEquals(0, $result['summary']['errors']);
  }

  /**
   * Tests analyzeAntiPatterns with mixed severities.
   *
   * @covers ::analyzeAntiPatterns
   */
  public function testAnalyzeAntiPatternsMixedSeverities(): void {
    $templates = [
      'test.html.twig' => [
        'anti_patterns' => [
          [
            'pattern' => 'kint',
            'line' => 1,
            'code' => 'KINT_IN_TWIG',
            'message' => 'Debug function kint()',
            'severity' => 'error',
            'code_context' => [],
          ],
          [
            'pattern' => 'render_filter',
            'line' => 5,
            'code' => 'RENDER_FILTER_INEFFICIENT',
            'message' => 'Using |render filter',
            'severity' => 'warning',
            'code_context' => [],
          ],
          [
            'pattern' => 'static_service',
            'line' => 10,
            'code' => 'STATIC_SERVICE_CALL',
            'message' => 'Static service call',
            'severity' => 'info',
            'code_context' => [],
          ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('analyzeAntiPatterns', [$templates]);
    $this->assertCount(3, $result['results']);
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);
  }

  /**
   * Tests that Twig markers and rule overrides apply to anti-patterns.
   *
   * @covers ::analyzeAntiPatterns
   */
  public function testAnalyzeAntiPatternsMarkersAndOverrides(): void {
    $this->setProtectedProperty('ruleOverrides', RuleOverrides::fromString('DUMP_IN_TWIG disabled'));
    $content = implode("\n", [
      '{# audit-ignore-next-line: INLINE_STYLE_ATTRIBUTE -- width set at runtime. #}',
      '<th style="width: {{ width }}">',
      '<td style="color: red">',
      '{{ dump(x) }}',
    ]);
    $issue = static fn (string $code, int $line, string $severity): array => [
      'pattern' => strtolower($code),
      'line' => $line,
      'code' => $code,
      'message' => $code,
      'severity' => $severity,
      'code_context' => [],
    ];
    $templates = [
      'themes/custom/t/table.html.twig' => [
        'content' => $content,
        'anti_patterns' => [
          $issue('INLINE_STYLE_ATTRIBUTE', 2, 'warning'),
          $issue('INLINE_STYLE_ATTRIBUTE', 3, 'warning'),
          $issue('DUMP_IN_TWIG', 4, 'error'),
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('analyzeAntiPatterns', [$templates]);

    $this->assertSame([2, 3], array_column(array_column($result['results'], 'details'), 'line'));
    $this->assertSame(['info', 'warning'], array_column($result['results'], 'severity'));
    $this->assertSame(0, $result['summary']['errors']);
    $this->assertSame(1, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeFieldSync with no entity templates.
   *
   * @covers ::analyzeFieldSync
   */
  public function testAnalyzeFieldSyncNoEntityTemplates(): void {
    $templates = [
      'page.html.twig' => [
        'entity_type' => NULL,
        'bundle' => NULL,
        'fields_used' => [],
      ],
    ];
    $result = $this->invokeProtectedMethod('analyzeFieldSync', [$templates]);
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests analyzeFieldSync with missing fields.
   *
   * @covers ::analyzeFieldSync
   * @covers ::getViewModeFields
   */
  public function testAnalyzeFieldSyncMissingFields(): void {
    // Set up config to return field list.
    $viewModeConfig = $this->createMock(ImmutableConfig::class);
    $viewModeConfig->method('isNew')->willReturn(FALSE);
    $viewModeConfig->method('get')->willReturnMap([
      ['status', TRUE],
      [
        'content',
        [
          'field_image' => ['type' => 'entity_reference'],
          'field_tags' => ['type' => 'entity_reference'],
          'body' => ['type' => 'text_default'],
        ],
      ],
    ]);

    $this->configFactory->method('get')
      ->willReturnCallback(function ($name) use ($viewModeConfig) {
        if (str_starts_with($name, 'core.entity_view_display')) {
          return $viewModeConfig;
        }
        return $this->createMock(ImmutableConfig::class);
      });

    $templates = [
      'node--article.html.twig' => [
        'entity_type' => 'node',
        'bundle' => 'article',
        'view_mode' => 'default',
        'filename' => 'node--article',
        'uses_full_content' => FALSE,
        'uses_content_without' => FALSE,
        'uses_individual_fields' => TRUE,
        'fields_used' => ['field_image'],
        'fields_in_without' => [],
      ],
    ];
    $result = $this->invokeProtectedMethod('analyzeFieldSync', [$templates]);
    // field_tags is configured but not used.
    $missing = array_filter(
      $result['results'],
      fn($r) => $r['code'] === 'FIELD_CONFIGURED_NOT_USED'
    );
    $this->assertNotEmpty($missing);
  }

  /**
   * Tests analyzeFieldSync with excludable fields.
   *
   * @covers ::analyzeFieldSync
   */
  public function testAnalyzeFieldSyncExcludableFields(): void {
    $viewModeConfig = $this->createMock(ImmutableConfig::class);
    $viewModeConfig->method('isNew')->willReturn(FALSE);
    $viewModeConfig->method('get')->willReturnMap([
      ['status', TRUE],
      [
        'content',
        [
          'field_image' => ['type' => 'entity_reference'],
          'field_tags' => ['type' => 'entity_reference'],
        ],
      ],
    ]);

    $this->configFactory->method('get')
      ->willReturnCallback(function ($name) use ($viewModeConfig) {
        if (str_starts_with($name, 'core.entity_view_display')) {
          return $viewModeConfig;
        }
        return $this->createMock(ImmutableConfig::class);
      });

    $templates = [
      'node--article.html.twig' => [
        'entity_type' => 'node',
        'bundle' => 'article',
        'view_mode' => 'default',
        'filename' => 'node--article',
        'uses_full_content' => TRUE,
        'uses_content_without' => TRUE,
        'uses_individual_fields' => TRUE,
        'fields_used' => [],
        'fields_in_without' => ['field_tags'],
      ],
    ];
    $result = $this->invokeProtectedMethod('analyzeFieldSync', [$templates]);
    $excludable = array_filter(
      $result['results'],
      fn($r) => $r['code'] === 'FIELD_EXCLUDABLE_IN_VIEWMODE'
    );
    $this->assertNotEmpty($excludable);
  }

  /**
   * Tests getViewModeFields with valid config.
   *
   * @covers ::getViewModeFields
   */
  public function testGetViewModeFieldsValid(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('isNew')->willReturn(FALSE);
    $config->method('get')->willReturnMap([
      ['status', TRUE],
      [
        'content',
        [
          'field_image' => ['type' => 'entity_reference'],
          'field_tags' => ['type' => 'entity_reference'],
          'body' => ['type' => 'text_default'],
        ],
      ],
    ]);

    $this->configFactory->method('get')
      ->willReturn($config);

    $result = $this->invokeProtectedMethod('getViewModeFields', [
      'node', 'article', 'default',
    ]);
    $this->assertContains('field_image', $result);
    $this->assertContains('field_tags', $result);
    // 'body' does not start with 'field_'.
    $this->assertNotContains('body', $result);
  }

  /**
   * Tests getViewModeFields with new (empty) config.
   *
   * @covers ::getViewModeFields
   */
  public function testGetViewModeFieldsNew(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('isNew')->willReturn(TRUE);

    $this->configFactory->method('get')
      ->willReturn($config);

    $result = $this->invokeProtectedMethod('getViewModeFields', [
      'node', 'article', 'custom_mode',
    ]);
    $this->assertEmpty($result);
  }

  /**
   * Tests extractFunctionBody extracts correctly.
   *
   * @covers ::extractFunctionBody
   */
  public function testExtractFunctionBody(): void {
    $content = 'function test() { return 1; } other stuff';
    $result = $this->invokeProtectedMethod('extractFunctionBody', [$content, 0]);
    $this->assertEquals('{ return 1; }', $result);
  }

  /**
   * Tests extractFunctionBody with nested braces.
   *
   * @covers ::extractFunctionBody
   */
  public function testExtractFunctionBodyNested(): void {
    $content = 'function test() { if (true) { return 1; } } after';
    $result = $this->invokeProtectedMethod('extractFunctionBody', [$content, 0]);
    $this->assertEquals('{ if (true) { return 1; } }', $result);
  }

  /**
   * Tests extractFunctionBody with no opening brace.
   *
   * @covers ::extractFunctionBody
   */
  public function testExtractFunctionBodyNoBrace(): void {
    $content = 'function test()';
    $result = $this->invokeProtectedMethod('extractFunctionBody', [$content, 0]);
    $this->assertEquals('', $result);
  }

  /**
   * Tests analyzeSuggestionLogic with suggestions.
   *
   * @covers ::analyzeSuggestionLogic
   */
  public function testAnalyzeSuggestionLogicWithSuggestions(): void {
    $body = '{ $suggestions[] = \'node__article\'; $suggestions[] = \'node__full\'; }';
    $result = $this->invokeProtectedMethod('analyzeSuggestionLogic', [$body]);
    $this->assertTrue($result['adds_suggestions']);
    $this->assertCount(2, $result['suggestion_lines']);
    $this->assertEquals("'node__article'", $result['suggestion_lines'][0]);
  }

  /**
   * Tests analyzeSuggestionLogic with array_push.
   *
   * @covers ::analyzeSuggestionLogic
   */
  public function testAnalyzeSuggestionLogicArrayPush(): void {
    $body = '{ array_push($suggestions, \'node__custom\'); }';
    $result = $this->invokeProtectedMethod('analyzeSuggestionLogic', [$body]);
    $this->assertTrue($result['adds_suggestions']);
    $this->assertCount(1, $result['suggestion_lines']);
  }

  /**
   * Tests analyzeSuggestionLogic with no suggestions.
   *
   * @covers ::analyzeSuggestionLogic
   */
  public function testAnalyzeSuggestionLogicEmpty(): void {
    $body = '{ return $suggestions; }';
    $result = $this->invokeProtectedMethod('analyzeSuggestionLogic', [$body]);
    $this->assertFalse($result['adds_suggestions']);
    $this->assertEmpty($result['suggestion_lines']);
  }

  /**
   * Tests getLineNumber for various offsets.
   *
   * @covers ::getLineNumber
   * @dataProvider lineNumberProvider
   */
  #[DataProvider('lineNumberProvider')]
  public function testGetLineNumber(string $content, int $offset, int $expected): void {
    $result = $this->invokeProtectedMethod('getLineNumber', [$content, $offset]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testGetLineNumber.
   *
   * @return array<string, array{string, int, int}>
   *   Test cases.
   */
  public static function lineNumberProvider(): array {
    return [
      'first line' => ["line1\nline2\nline3", 0, 1],
      'second line' => ["line1\nline2\nline3", 6, 2],
      'third line' => ["line1\nline2\nline3", 12, 3],
    ];
  }

  /**
   * Tests calculateScores with perfect scores.
   *
   * @covers ::calculateScores
   * @covers ::calculateCacheBubblingScore
   * @covers ::calculateAntiPatternsScore
   * @covers ::calculateFieldOptimizationScore
   * @covers ::calculateExternalLibrariesScore
   */
  public function testCalculateScoresPerfect(): void {
    $stats = [
      'templates_without_content' => 0,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $files = [
      'anti_patterns' => ['results' => []],
      'preprocess_antipatterns' => ['results' => []],
      'field_sync' => ['results' => []],
      'external_libraries' => ['results' => []],
    ];
    $result = $this->invokeProtectedMethod('calculateScores', [$stats, $files]);
    $this->assertEquals(100, $result['factors']['cache_bubbling']['score']);
    $this->assertEquals(100, $result['factors']['anti_patterns']['score']);
    $this->assertEquals(100, $result['factors']['field_optimization']['score']);
    $this->assertEquals(100, $result['factors']['external_libraries']['score']);
  }

  /**
   * Tests calculateScores with cache bubbling issues.
   *
   * @covers ::calculateScores
   * @covers ::calculateCacheBubblingScore
   * @covers ::calculateAntiPatternsScore
   * @covers ::calculateFieldOptimizationScore
   * @covers ::calculateExternalLibrariesScore
   */
  public function testCalculateScoresWithCacheBubblingIssues(): void {
    $stats = [
      'templates_without_content' => 3,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $files = [
      'anti_patterns' => ['results' => []],
      'preprocess_antipatterns' => ['results' => []],
      'field_sync' => ['results' => []],
      'external_libraries' => ['results' => []],
    ];
    $result = $this->invokeProtectedMethod('calculateScores', [$stats, $files]);
    // 100 - (3 * 20) = 40.
    $this->assertEquals(40, $result['factors']['cache_bubbling']['score']);
  }

  /**
   * Tests calculateScores with anti-pattern issues.
   *
   * @covers ::calculateScores
   * @covers ::calculateCacheBubblingScore
   * @covers ::calculateAntiPatternsScore
   * @covers ::calculateFieldOptimizationScore
   * @covers ::calculateExternalLibrariesScore
   */
  public function testCalculateScoresWithAntiPatterns(): void {
    $stats = [
      'templates_without_content' => 0,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $files = [
      'anti_patterns' => [
        'results' => [
          ['severity' => 'error'],
          ['severity' => 'warning'],
          ['severity' => 'notice'],
          // Informational and acknowledged items do not cost points.
          ['severity' => 'info'],
        ],
      ],
      'preprocess_antipatterns' => ['results' => []],
      'field_sync' => ['results' => []],
      'external_libraries' => ['results' => []],
    ];
    $result = $this->invokeProtectedMethod('calculateScores', [$stats, $files]);
    // 100 - (1*15) - (1*8) - (1*3) = 74.
    $this->assertEquals(74, $result['factors']['anti_patterns']['score']);
  }

  /**
   * Tests calculateScores with field optimization issues.
   *
   * @covers ::calculateScores
   * @covers ::calculateCacheBubblingScore
   * @covers ::calculateAntiPatternsScore
   * @covers ::calculateFieldOptimizationScore
   * @covers ::calculateExternalLibrariesScore
   */
  public function testCalculateScoresWithFieldIssues(): void {
    $stats = [
      'templates_without_content' => 0,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $files = [
      'anti_patterns' => ['results' => []],
      'preprocess_antipatterns' => ['results' => []],
      'field_sync' => [
        'results' => [
          ['details' => ['type' => 'missing']],
          ['details' => ['type' => 'excludable']],
          ['details' => ['type' => 'unknown']],
        ],
      ],
      'external_libraries' => ['results' => []],
    ];
    $result = $this->invokeProtectedMethod('calculateScores', [$stats, $files]);
    // 100 - ((1+1)*5) - (1*2) = 88.
    $this->assertEquals(88, $result['factors']['field_optimization']['score']);
  }

  /**
   * Tests calculateScores with external library issues.
   *
   * @covers ::calculateScores
   * @covers ::calculateCacheBubblingScore
   * @covers ::calculateAntiPatternsScore
   * @covers ::calculateFieldOptimizationScore
   * @covers ::calculateExternalLibrariesScore
   */
  public function testCalculateScoresWithExternalLibraries(): void {
    $stats = [
      'templates_without_content' => 0,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $files = [
      'anti_patterns' => ['results' => []],
      'preprocess_antipatterns' => ['results' => []],
      'field_sync' => ['results' => []],
      'external_libraries' => [
        'results' => [
          [
            'details' => [
              'assets' => [
            ['url' => 'https://cdn.example.com/lib.js'],
            ['url' => 'https://cdn.example.com/lib.css'],
              ],
            ],
          ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('calculateScores', [$stats, $files]);
    // 1 lib * 10 = 10, plus (2-1)*5 = 5 extra assets penalty.
    // Score = 100 - 10 - 5 = 85.
    $this->assertEquals(85, $result['factors']['external_libraries']['score']);
  }

  /**
   * Tests calculateScores never goes below 0.
   *
   * @covers ::calculateScores
   * @covers ::calculateCacheBubblingScore
   * @covers ::calculateAntiPatternsScore
   * @covers ::calculateFieldOptimizationScore
   * @covers ::calculateExternalLibrariesScore
   */
  public function testCalculateScoresFloorAtZero(): void {
    $stats = [
      'templates_without_content' => 10,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $files = [
      'anti_patterns' => ['results' => []],
      'preprocess_antipatterns' => ['results' => []],
      'field_sync' => ['results' => []],
      'external_libraries' => ['results' => []],
    ];
    $result = $this->invokeProtectedMethod('calculateScores', [$stats, $files]);
    $this->assertEquals(0, $result['factors']['cache_bubbling']['score']);
  }

  /**
   * Tests getAuditChecks returns all expected checks.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();
    $this->assertArrayHasKey('cache_bubbling', $checks);
    $this->assertArrayHasKey('anti_patterns', $checks);
    $this->assertArrayHasKey('field_sync', $checks);
    $this->assertArrayHasKey('theme_suggestions', $checks);
    $this->assertArrayHasKey('preprocess_antipatterns', $checks);
    $this->assertArrayHasKey('external_libraries', $checks);
  }

  /**
   * Tests getAuditChecks specifies correct score weights.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksScoreWeights(): void {
    $checks = $this->analyzer->getAuditChecks();
    $this->assertTrue($checks['cache_bubbling']['affects_score']);
    $this->assertTrue($checks['anti_patterns']['affects_score']);
    $this->assertTrue($checks['field_sync']['affects_score']);
    $this->assertFalse($checks['theme_suggestions']['affects_score']);
    $this->assertFalse($checks['preprocess_antipatterns']['affects_score']);
    $this->assertTrue($checks['external_libraries']['affects_score']);
  }

  /**
   * Tests buildConfigurationForm returns expected elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $form = $this->analyzer->buildConfigurationForm([]);
    $this->assertArrayHasKey('ignore_cache_analysis', $form);
    $this->assertArrayHasKey('ignore_anti_patterns', $form);
    $this->assertArrayHasKey('ignore_field_sync', $form);
    $this->assertArrayHasKey('ignore_theme_suggestions', $form);
    $this->assertArrayHasKey('ignore_preprocess_analysis', $form);
    $this->assertArrayHasKey('ignore_external_libraries', $form);
  }

  /**
   * Tests buildConfigurationForm with existing values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormDefaults(): void {
    $config = ['ignore_cache_analysis' => TRUE];
    $form = $this->analyzer->buildConfigurationForm($config);
    $this->assertTrue($form['ignore_cache_analysis']['#default_value']);
    $this->assertFalse($form['ignore_anti_patterns']['#default_value']);
  }

  /**
   * Tests buildCheckContent dispatches correctly.
   *
   * @covers ::buildCheckContent
   * @covers ::getCacheBubblingContent
   * @covers ::getAntiPatternsContent
   * @covers ::getFieldOptimizationContent
   * @covers ::getThemeSuggestionsContent
   * @covers ::getPreprocessAntiPatternsContent
   * @covers ::getExternalLibrariesContent
   */
  public function testBuildCheckContentDefault(): void {
    $result = $this->analyzer->buildCheckContent('unknown_check', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests detectAssetType detects CSS section.
   *
   * The method trims lines and looks for css:/js: headers.
   * It stops at any library-like definition. So we need
   * css: directly before the URL line without intervening
   * section headers.
   *
   * @covers ::detectAssetType
   */
  public function testDetectAssetTypeCss(): void {
    $lines = [
      'my_library:',
      '  css:',
      '      https://cdn.example.com/style.css: {}',
    ];
    $result = $this->invokeProtectedMethod('detectAssetType', [$lines, 2]);
    $this->assertEquals('css', $result);
  }

  /**
   * Tests detectAssetType detects JS section.
   *
   * @covers ::detectAssetType
   */
  public function testDetectAssetTypeJs(): void {
    $lines = [
      'my_library:',
      '  js:',
      '    https://cdn.example.com/script.js: {}',
    ];
    $result = $this->invokeProtectedMethod('detectAssetType', [$lines, 2]);
    $this->assertEquals('js', $result);
  }

  /**
   * Tests detectAssetType returns unknown when no section found.
   *
   * @covers ::detectAssetType
   */
  public function testDetectAssetTypeUnknown(): void {
    $lines = [
      'my_library:',
      '  https://cdn.example.com/something: {}',
    ];
    $result = $this->invokeProtectedMethod('detectAssetType', [$lines, 1]);
    $this->assertEquals('unknown', $result);
  }

  /**
   * Tests isInsideLicenseBlock inside license.
   *
   * @covers ::isInsideLicenseBlock
   * @covers ::checkLineForLicenseContext
   */
  public function testIsInsideLicenseBlockTrue(): void {
    $lines = [
      'my_library:',
      '  license:',
      '    name: MIT',
      '    url: https://opensource.org/licenses/MIT',
    ];
    $result = $this->invokeProtectedMethod('isInsideLicenseBlock', [$lines, 3]);
    $this->assertTrue($result);
  }

  /**
   * Tests isInsideLicenseBlock outside license.
   *
   * @covers ::isInsideLicenseBlock
   * @covers ::checkLineForLicenseContext
   */
  public function testIsInsideLicenseBlockFalse(): void {
    $lines = [
      'my_library:',
      '  js:',
      '    https://cdn.example.com/script.js: {}',
    ];
    $result = $this->invokeProtectedMethod('isInsideLicenseBlock', [$lines, 2]);
    $this->assertFalse($result);
  }

  /**
   * Tests isInsideLicenseBlock at root level.
   *
   * @covers ::isInsideLicenseBlock
   */
  public function testIsInsideLicenseBlockRootLevel(): void {
    $lines = [
      'my_library:',
    ];
    $result = $this->invokeProtectedMethod('isInsideLicenseBlock', [$lines, 0]);
    $this->assertFalse($result);
  }

  /**
   * Tests addExternalLibraryResult creates proper result.
   *
   * @covers ::addExternalLibraryResult
   */
  public function testAddExternalLibraryResult(): void {
    $results = [];
    $warnings = 0;
    $assets = [
      ['url' => 'https://cdn.example.com/style.css', 'type' => 'css', 'line' => 5],
      ['url' => 'https://cdn.example.com/script.js', 'type' => 'js', 'line' => 10],
    ];

    $this->invokeProtectedMethod('addExternalLibraryResult', [
      &$results,
      &$warnings,
      'mytheme.libraries.yml',
      'bootstrap',
      $assets,
    ]);

    $this->assertCount(1, $results);
    $this->assertEquals(1, $warnings);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('EXTERNAL_LIBRARY', $results[0]['code']);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('mytheme.libraries.yml', $results[0]['details']['file']);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('bootstrap', $results[0]['details']['library']);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals(1, $results[0]['details']['css_count']);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals(1, $results[0]['details']['js_count']);
  }

  /**
   * Tests getCompiledPatterns returns cached patterns.
   *
   * @covers ::getCompiledPatterns
   */
  public function testGetCompiledPatterns(): void {
    // Reset cache.
    $this->setProtectedProperty('compiledPatterns', NULL);

    $result = $this->invokeProtectedMethod('getCompiledPatterns', []);
    $this->assertIsArray($result);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('kint', $result);
    $this->assertArrayHasKey('dump', $result);

    // Call again to test caching.
    $result2 = $this->invokeProtectedMethod('getCompiledPatterns', []);
    $this->assertEquals($result, $result2);
  }

  /**
   * Tests getAntiPatternFix returns fix for known code.
   *
   * @covers ::getAntiPatternFix
   * @covers ::getAntiPatternsByCode
   */
  public function testGetAntiPatternFixKnown(): void {
    $result = $this->invokeProtectedMethod('getAntiPatternFix', ['KINT_IN_TWIG']);
    $this->assertIsArray($result);
    $this->assertSame(['problem', 'solution'], array_keys($result));
    $this->assertStringContainsString('kint()', (string) $result['problem']);
    $this->assertStringNotContainsString('<p>', (string) $result['problem']);
  }

  /**
   * Tests getAntiPatternFix returns null for unknown code.
   *
   * @covers ::getAntiPatternFix
   */
  public function testGetAntiPatternFixUnknown(): void {
    $result = $this->invokeProtectedMethod('getAntiPatternFix', ['NONEXISTENT_CODE']);
    $this->assertNull($result);
  }

  /**
   * Tests every anti-pattern fix is explanation parts without block markup.
   *
   * @covers ::getAntiPatternTexts
   */
  public function testAntiPatternFixesAreExplanationParts(): void {
    $texts = $this->invokeProtectedMethod('getAntiPatternTexts', []);
    $this->assertNotEmpty($texts);
    foreach ($texts as $key => $text) {
      $this->assertIsArray($text['fix'], $key);
      array_walk_recursive($text['fix'], function ($value, $part) use ($key): void {
        if ($part === 'code') {
          return;
        }
        $this->assertDoesNotMatchRegularExpression('/<(p|ul|ol|li|br|pre|div)\b|&nbsp;/', (string) $value, $key);
      });
    }
  }

  /**
   * Tests getAntiPatternTags returns tags for known code.
   *
   * @covers ::getAntiPatternTags
   * @covers ::getAntiPatternsByCode
   */
  public function testGetAntiPatternTagsKnown(): void {
    $result = $this->invokeProtectedMethod('getAntiPatternTags', ['KINT_IN_TWIG']);
    $this->assertContains('debug', $result);
    $this->assertContains('security', $result);
    $this->assertContains('performance', $result);
  }

  /**
   * Tests getAntiPatternTags returns empty for unknown code.
   *
   * @covers ::getAntiPatternTags
   */
  public function testGetAntiPatternTagsUnknown(): void {
    $result = $this->invokeProtectedMethod('getAntiPatternTags', ['NONEXISTENT_CODE']);
    $this->assertEmpty($result);
  }

  /**
   * Tests collectAntiPatterns merges sources.
   *
   * @covers ::collectAntiPatterns
   */
  public function testCollectAntiPatterns(): void {
    $files = [
      'anti_patterns' => [
        'results' => [['code' => 'A'], ['code' => 'B']],
      ],
      'preprocess_antipatterns' => [
        'results' => [['code' => 'C']],
      ],
    ];
    $result = $this->invokeProtectedMethod('collectAntiPatterns', [$files]);
    $this->assertCount(3, $result);
  }

  /**
   * Tests collectAntiPatterns with missing keys.
   *
   * @covers ::collectAntiPatterns
   */
  public function testCollectAntiPatternsEmpty(): void {
    $result = $this->invokeProtectedMethod('collectAntiPatterns', [[]]);
    $this->assertEmpty($result);
  }

  /**
   * Tests sortBySeverity orders correctly.
   *
   * @covers ::sortBySeverity
   */
  public function testSortBySeverity(): void {
    $items = [
      ['severity' => 'info'],
      ['severity' => 'error'],
      ['severity' => 'warning'],
      ['severity' => 'notice'],
    ];
    $this->invokeProtectedMethod('sortBySeverity', [&$items]);

    $this->assertEquals('error', $items[0]['severity']);
    $this->assertEquals('warning', $items[1]['severity']);
    $this->assertEquals('notice', $items[2]['severity']);
    $this->assertEquals('info', $items[3]['severity']);
  }

  /**
   * Tests buildAntiPatternItem formats correctly.
   *
   * @covers ::buildAntiPatternItem
   * @covers ::getAntiPatternFix
   * @covers ::getAntiPatternTags
   * @covers ::getAntiPatternsByCode
   */
  public function testBuildAntiPatternItem(): void {
    $ui = $this->createMock(AuditComponentBuilder::class);
    $ui->method('normalizeSeverity')->willReturnArgument(0);
    $ui->method('buildIssueCodeSnippet')->willReturn([]);

    $item = [
      'code' => 'KINT_IN_TWIG',
      'severity' => 'error',
      'message' => 'Debug function kint()',
      'details' => [
        'file' => 'test.html.twig',
        'line' => 5,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildAntiPatternItem', [$item, $ui]);

    $this->assertEquals('error', $result['severity']);
    $this->assertEquals('KINT_IN_TWIG', $result['code']);
    $this->assertEquals('Debug function kint()', $result['label']);
    $this->assertEquals('test.html.twig', $result['file']);
    // Preprocess codes do not have tags in ANTI_PATTERNS array.
  }

  /**
   * Tests runCacheBubblingSection when disabled.
   *
   * @covers ::runCacheBubblingSection
   */
  public function testRunCacheBubblingSectionDisabled(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn($key) => match ($key) {
        'ignore_cache_analysis' => TRUE,
        default => FALSE,
      });

    $files = [];
    $stats = [
      'templates_without_content' => 0,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $this->invokeProtectedMethod('runCacheBubblingSection', [
      $config, [], &$files, &$stats,
    ]);
    $this->assertArrayNotHasKey('cache_bubbling', $files);
  }

  /**
   * Tests runAntiPatternsSection when disabled.
   *
   * @covers ::runAntiPatternsSection
   */
  public function testRunAntiPatternsSectionDisabled(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn($key) => match ($key) {
        'ignore_anti_patterns' => TRUE,
        default => FALSE,
      });

    $files = [];
    $stats = ['anti_pattern_count' => 0];
    $this->invokeProtectedMethod('runAntiPatternsSection', [
      $config, [], &$files, &$stats,
    ]);
    $this->assertArrayNotHasKey('anti_patterns', $files);
  }

  /**
   * Tests runFieldSyncSection when disabled.
   *
   * @covers ::runFieldSyncSection
   */
  public function testRunFieldSyncSectionDisabled(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn($key) => match ($key) {
        'ignore_field_sync' => TRUE,
        default => FALSE,
      });

    $files = [];
    $stats = ['missing_fields_count' => 0, 'unknown_fields_count' => 0];
    $this->invokeProtectedMethod('runFieldSyncSection', [
      $config, [], &$files, &$stats,
    ]);
    $this->assertArrayNotHasKey('field_sync', $files);
  }

  /**
   * Tests runThemeSuggestionsSection when disabled.
   *
   * @covers ::runThemeSuggestionsSection
   */
  public function testRunThemeSuggestionsSectionDisabled(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn($key) => match ($key) {
        'ignore_theme_suggestions' => TRUE,
        default => FALSE,
      });

    $files = [];
    $this->invokeProtectedMethod('runThemeSuggestionsSection', [
      $config, &$files,
    ]);
    $this->assertArrayNotHasKey('theme_suggestions', $files);
  }

  /**
   * Tests runPreprocessSection when disabled.
   *
   * @covers ::runPreprocessSection
   */
  public function testRunPreprocessSectionDisabled(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn($key) => match ($key) {
        'ignore_preprocess_analysis' => TRUE,
        default => FALSE,
      });

    $files = [];
    $stats = ['anti_pattern_count' => 0];
    $this->invokeProtectedMethod('runPreprocessSection', [
      $config, &$files, &$stats,
    ]);
    $this->assertArrayNotHasKey('preprocess_antipatterns', $files);
  }

  /**
   * Tests runExternalLibrariesSection when disabled.
   *
   * @covers ::runExternalLibrariesSection
   */
  public function testRunExternalLibrariesSectionDisabled(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn($key) => match ($key) {
        'ignore_external_libraries' => TRUE,
        default => FALSE,
      });

    $files = [];
    $stats = [];
    $this->invokeProtectedMethod('runExternalLibrariesSection', [
      $config, &$files, &$stats,
    ]);
    $this->assertArrayNotHasKey('external_libraries', $files);
  }

  /**
   * Tests getThemeSuggestionsContent with empty results.
   *
   * @covers ::getThemeSuggestionsContent
   */
  public function testGetThemeSuggestionsContentEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'markup', '#markup' => 'No hooks.']);

    $files = ['theme_suggestions' => ['results' => []]];
    $result = $this->invokeProtectedMethod('getThemeSuggestionsContent', [$files]);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests getThemeSuggestionsContent with results.
   *
   * @covers ::getThemeSuggestionsContent
   * @covers ::buildThemeSuggestionRow
   * @covers ::formatSuggestionLines
   */
  public function testGetThemeSuggestionsContentWithResults(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')->willReturn([]);
    $this->componentBuilder->method('table')->willReturn([
      '#type' => 'table',
    ]);
    $this->componentBuilder->method('itemName')
      ->willReturn('mytheme_theme_suggestions_node');

    $files = [
      'theme_suggestions' => [
        'results' => [
          [
            'details' => [
              'function' => 'mytheme_theme_suggestions_node',
              'file' => 'mytheme.theme',
              'line' => 10,
              'suggestion_lines' => ["'node__custom'"],
            ],
          ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('getThemeSuggestionsContent', [$files]);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests getCacheBubblingContent with no errors.
   *
   * @covers ::getCacheBubblingContent
   * @covers ::formatCacheBubblingIssue
   * @covers ::getCacheBubblingLabelAndFix
   */
  public function testGetCacheBubblingContentNoErrors(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'markup']);

    $files = ['cache_bubbling' => ['results' => []]];
    $result = $this->invokeProtectedMethod('getCacheBubblingContent', [$files]);
    $this->assertIsArray($result);
  }

  /**
   * Tests getAntiPatternsContent delegates to UI builder.
   *
   * @covers ::getAntiPatternsContent
   * @covers ::collectAntiPatterns
   * @covers ::sortBySeverity
   * @covers ::buildAntiPatternItem
   */
  public function testGetAntiPatternsContent(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'markup']);

    $files = [
      'anti_patterns' => ['results' => []],
      'preprocess_antipatterns' => ['results' => []],
    ];
    $result = $this->invokeProtectedMethod('getAntiPatternsContent', [$files]);
    $this->assertIsArray($result);
  }

  /**
   * Tests getPreprocessAntiPatternsContent delegates to UI builder.
   *
   * @covers ::getPreprocessAntiPatternsContent
   * @covers ::buildPreprocessAntiPatternItem
   * @covers ::getPreprocessAntiPatternFix
   * @covers ::buildPreprocessAntiPatternLabel
   */
  public function testGetPreprocessAntiPatternsContent(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'markup']);

    $files = ['preprocess_antipatterns' => ['results' => []]];
    $result = $this->invokeProtectedMethod('getPreprocessAntiPatternsContent', [$files]);
    $this->assertIsArray($result);
  }

  /**
   * Tests getFieldOptimizationContent delegates to UI builder.
   *
   * @covers ::getFieldOptimizationContent
   * @covers ::getFieldOptimizationFixes
   * @covers ::buildFieldOptimizationItem
   */
  public function testGetFieldOptimizationContent(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'markup']);

    $files = ['field_sync' => ['results' => []]];
    $result = $this->invokeProtectedMethod('getFieldOptimizationContent', [$files]);
    $this->assertIsArray($result);
  }

  /**
   * Tests getExternalLibrariesContent delegates to UI builder.
   *
   * @covers ::getExternalLibrariesContent
   * @covers ::buildExternalLibraryLabel
   * @covers ::buildAssetUrlsSample
   */
  public function testGetExternalLibrariesContent(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'markup']);

    $files = ['external_libraries' => ['results' => []]];
    $result = $this->invokeProtectedMethod('getExternalLibrariesContent', [$files]);
    $this->assertIsArray($result);
  }

  /**
   * Tests getScanDirectories returns cached value.
   *
   * @covers ::getScanDirectories
   */
  public function testGetScanDirectoriesCached(): void {
    $dirs = ['/tmp/test'];
    $this->setProtectedProperty('scanDirectories', $dirs);
    $result = $this->invokeProtectedMethod('getScanDirectories', []);
    $this->assertEquals($dirs, $result);
  }

  /**
   * Tests processPatternForLine skips NULL patterns.
   *
   * @covers ::processPatternForLine
   */
  public function testProcessPatternForLineSkipsNull(): void {
    $info = ['anti_patterns' => []];
    $this->invokeProtectedMethod('processPatternForLine', [
      'some line', 0, ['some line'], 'missing_documentation',
      ['pattern' => NULL, 'code' => 'TEST', 'message' => 'Test'],
      'test.html.twig', &$info,
    ]);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($info['anti_patterns']);
  }

  /**
   * Tests processPatternForLine matches pattern.
   *
   * @covers ::processPatternForLine
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   */
  public function testProcessPatternForLineMatch(): void {
    $info = ['anti_patterns' => []];
    $this->invokeProtectedMethod('processPatternForLine', [
      '{{ kint(content) }}', 0, ['{{ kint(content) }}'], 'kint',
      [
        'pattern' => '/\{\{\s*kint\s*\(/i',
        'code' => 'KINT_IN_TWIG',
        'message' => 'Debug function kint()',
        'severity' => 'error',
      ],
      'test.html.twig', &$info,
    ]);
    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($info['anti_patterns']);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('KINT_IN_TWIG', $info['anti_patterns'][0]['code']);
  }

  /**
   * Tests processPatternForLine with file exclusion.
   *
   * @covers ::processPatternForLine
   * @covers ::shouldSkipFile
   */
  public function testProcessPatternForLineFileExclusion(): void {
    $info = ['anti_patterns' => []];
    $this->invokeProtectedMethod('processPatternForLine', [
      '<style>body{}</style>', 0, ['<style>body{}</style>'], 'inline_css',
      [
        'pattern' => '/<style\b[^>]*>/i',
        'code' => 'INLINE_CSS_IN_TWIG',
        'message' => 'Inline CSS',
        'severity' => 'warning',
        'file_exclude' => ['simplenews-'],
      ],
      'simplenews-newsletter.html.twig', &$info,
    ]);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($info['anti_patterns']);
  }

  /**
   * Tests processPatternForLine with content exclusion.
   *
   * @covers ::processPatternForLine
   * @covers ::shouldSkipContent
   */
  public function testProcessPatternForLineContentExclusion(): void {
    $info = ['anti_patterns' => []];
    $this->invokeProtectedMethod('processPatternForLine', [
      '{{ "Hello world"|t }}', 0, ['{{ "Hello world"|t }}'], 't_filter_variable',
      [
        'pattern' => '/\{\{\s*[a-z_][a-z0-9_]*\s*\|\s*t\s*[}\|]/',
        'code' => 'T_FILTER_ON_VARIABLE',
        'message' => '|t filter used on variable',
        'severity' => 'error',
        'exclude' => ['"', "'"],
      ],
      'test.html.twig', &$info,
    ]);
    // The line contains a quote, so it should be excluded.
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($info['anti_patterns']);
  }

  /**
   * Helper methods from merged tests.
   */

  /**
   * Creates an empty template info array for testing.
   *
   * @return array<string, mixed>
   *   Empty template info structure.
   */
  protected function createEmptyTemplateInfo(): array {
    return [
      'file' => 'themes/custom/mytheme/templates/test.html.twig',
      'filename' => 'test',
      'content' => '',
      'entity_type' => NULL,
      'bundle' => NULL,
      'view_mode' => NULL,
      'uses_full_content' => FALSE,
      'uses_content_without' => FALSE,
      'uses_individual_fields' => FALSE,
      'fields_used' => [],
      'fields_in_without' => [],
      'anti_patterns' => [],
    ];
  }

  /**
   * Creates a template info array with file and content set.
   *
   * @param string $content
   *   The template content.
   * @param string $file
   *   The file path.
   *
   * @return array<string, mixed>
   *   Template info structure.
   */
  protected function createTemplateInfoWithFile(string $content, string $file = 'themes/custom/mytheme/templates/node--article.html.twig'): array {
    $info = $this->createEmptyTemplateInfo();
    $info['file'] = $file;
    $info['content'] = $content;
    return $info;
  }

  /**
   * Filters anti-patterns by their code.
   *
   * @param array<string, mixed> $info
   *   The template info array.
   * @param string $code
   *   The anti-pattern code to filter for.
   *
   * @return array<int, array<string, mixed>>
   *   Filtered anti-patterns.
   */
  protected function getAntiPatternsByCode(array $info, string $code): array {
    return array_values(array_filter(
      $info['anti_patterns'],
      fn(array $pattern) => $pattern['code'] === $code
    ));
  }

  /**
   * Merged unique tests from the main module test file.
   *
   * These tests were originally in the misplaced
   * audit/tests/src/Unit/Plugin/AuditAnalyzer/TwigAnalyzerTest.php file
   * and have been merged here as they provide unique coverage.
   */

  /**
   * Tests parseTemplateName with block-content entity type.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   */
  public function testParseTemplateNameBlockContent(): void {
    $info = $this->createEmptyTemplateInfo();
    $this->invokeProtectedMethod('parseTemplateName', ['block-content--hero--default', &$info]);

    $this->assertEquals('block_content', $info['entity_type']);
    $this->assertEquals('hero', $info['bundle']);
    $this->assertEquals('default', $info['view_mode']);
  }

  /**
   * Tests parseTemplateName with paragraph entity type.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   */
  public function testParseTemplateNameParagraph(): void {
    $info = $this->createEmptyTemplateInfo();
    $this->invokeProtectedMethod('parseTemplateName', ['paragraph--text--default', &$info]);

    $this->assertEquals('paragraph', $info['entity_type']);
    $this->assertEquals('text', $info['bundle']);
    $this->assertEquals('default', $info['view_mode']);
  }

  /**
   * Tests parseTemplateName with media entity type.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   */
  public function testParseTemplateNameMedia(): void {
    $info = $this->createEmptyTemplateInfo();
    $this->invokeProtectedMethod('parseTemplateName', ['media--image--teaser', &$info]);

    $this->assertEquals('media', $info['entity_type']);
    $this->assertEquals('image', $info['bundle']);
    $this->assertEquals('teaser', $info['view_mode']);
  }

  /**
   * Tests parseTemplateName with user entity type.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   */
  public function testParseTemplateNameUser(): void {
    $info = $this->createEmptyTemplateInfo();
    $this->invokeProtectedMethod('parseTemplateName', ['user--compact', &$info]);

    $this->assertEquals('user', $info['entity_type']);
    $this->assertNull($info['bundle']);
    $this->assertEquals('compact', $info['view_mode']);
  }

  /**
   * Tests parseTemplateName with comment entity type.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   */
  public function testParseTemplateNameComment(): void {
    $info = $this->createEmptyTemplateInfo();
    $this->invokeProtectedMethod('parseTemplateName', ['comment--comment--full', &$info]);

    $this->assertEquals('comment', $info['entity_type']);
    $this->assertEquals('comment', $info['bundle']);
    $this->assertEquals('full', $info['view_mode']);
  }

  /**
   * Tests parseTemplateName with an empty filename part.
   *
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   */
  public function testParseTemplateNameEmptyFirstPart(): void {
    $info = $this->createEmptyTemplateInfo();
    $this->invokeProtectedMethod('parseTemplateName', ['--article--teaser', &$info]);

    $this->assertNull($info['entity_type']);
    $this->assertNull($info['bundle']);
    $this->assertNull($info['view_mode']);
  }

  /**
   * Tests analyzeContentUsage with no content usage at all.
   *
   * @covers ::analyzeContentUsage
   * @covers ::detectCommentedContent
   * @covers ::detectSingleLineCommentedContent
   * @covers ::detectMultilineCommentedContent
   * @covers ::detectContentVariableUsage
   */
  public function testAnalyzeContentUsageNoContentUsage(): void {
    $content = '<div><p>Just static HTML</p></div>';
    $info = $this->createEmptyTemplateInfo();

    $this->invokeProtectedMethod('analyzeContentUsage', [$content, &$info]);

    $this->assertFalse($info['uses_full_content']);
    $this->assertFalse($info['uses_content_without']);
    $this->assertFalse($info['uses_individual_fields']);
    $this->assertFalse($info['content_is_commented']);
  }

  /**
   * Tests analyzeContentUsage extracts single field from without().
   *
   * @covers ::analyzeContentUsage
   * @covers ::detectCommentedContent
   * @covers ::detectSingleLineCommentedContent
   * @covers ::detectMultilineCommentedContent
   * @covers ::detectContentVariableUsage
   */
  public function testAnalyzeContentUsageWithoutSingleField(): void {
    $content = "<div>{{ content|without('field_body') }}</div>";
    $info = $this->createEmptyTemplateInfo();

    $this->invokeProtectedMethod('analyzeContentUsage', [$content, &$info]);

    $this->assertTrue($info['uses_full_content']);
    $this->assertTrue($info['uses_content_without']);
    $this->assertContains('field_body', $info['fields_in_without']);
  }

  /**
   * Tests detectAntiPatterns detects |t filter on variable.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsTranslationFilterOnVariable(): void {
    $content = "<div>{{ my_variable|t }}</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'T_FILTER_ON_VARIABLE');
    $this->assertCount(1, $patterns);
    $this->assertEquals('error', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns does NOT flag |t filter on string literal.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsTranslationFilterOnStringLiteralNotFlagged(): void {
    $content = '{{ "Read more"|t }}';
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'T_FILTER_ON_VARIABLE');
    $this->assertCount(0, $patterns);
  }

  /**
   * Tests detectAntiPatterns detects drupal_entity() as warning.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsDrupalEntity(): void {
    $content = "<div>{{ drupal_entity('node', 5) }}</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'DRUPAL_ENTITY_IN_TWIG');
    $this->assertCount(1, $patterns);
    $this->assertEquals('warning', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns detects deprecated node_load().
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsNodeLoad(): void {
    $content = "<div>{{ node_load(5) }}</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'NODE_LOAD_DEPRECATED');
    $this->assertCount(1, $patterns);
    $this->assertEquals('warning', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns detects deprecated user_load().
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsUserLoad(): void {
    $content = "<div>{{ user_load(1) }}</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'USER_LOAD_DEPRECATED');
    $this->assertCount(1, $patterns);
    $this->assertEquals('warning', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns detects deprecated entity_load().
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsEntityLoad(): void {
    $content = "<div>{{ entity_load('node', 5) }}</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'ENTITY_LOAD_DEPRECATED');
    $this->assertCount(1, $patterns);
    $this->assertEquals('warning', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns detects |render filter.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsRenderFilter(): void {
    $content = "<div>{{ content.field_body|render }}</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'RENDER_FILTER_INEFFICIENT');
    $this->assertCount(1, $patterns);
    $this->assertEquals('warning', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns detects |raw filter on content field.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsRawContentField(): void {
    $content = "<div>{{ content.field_body|raw }}</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'RAW_FILTER_CONTENT');
    $this->assertCount(1, $patterns);
    $this->assertEquals('warning', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns detects render array drilling with #items.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsRenderArrayDrillingItems(): void {
    $content = "<div>{{ content.field_tags['#items'] }}</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'RENDER_ARRAY_DRILLING_ITEMS');
    $this->assertCount(1, $patterns);
    $this->assertEquals('error', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns detects render array drilling with #url.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsRenderArrayDrillingUrl(): void {
    $content = "<div>{{ content.field_link[0]['#url'] }}</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'RENDER_ARRAY_DRILLING_URL');
    $this->assertCount(1, $patterns);
    $this->assertEquals('error', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns detects static Drupal service calls.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsStaticService(): void {
    $content = "<div>{{ \\Drupal::service('entity_type.manager') }}</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'STATIC_SERVICE_CALL');
    $this->assertCount(1, $patterns);
    $this->assertEquals('info', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns detects dynamic class attribute XSS risk.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsAttributesAsString(): void {
    $content = '<div class="base {{ dynamic_class }}">content</div>';
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'ATTRIBUTES_AS_STRING');
    $this->assertCount(1, $patterns);
    $this->assertEquals('error', $patterns[0]['severity']);
  }

  /**
   * Tests detectAntiPatterns with clean template (no issues).
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsCleanTemplate(): void {
    $content = "{#\n/**\n * @file\n * Template for displaying a clean node.\n *\n * Available variables:\n * - content: The content render array.\n */\n#}\n<article{{ attributes }}>\n  {{ content }}\n</article>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $this->assertEmpty($info['anti_patterns']);
  }

  /**
   * Tests detectAntiPatterns with multiple issues in same template.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsMultipleIssues(): void {
    $content = "<div>{{ kint(node) }}</div>\n<p>{{ dump(content) }}</p>\n<span>{{ content.field_body|raw }}</span>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $kint = $this->getAntiPatternsByCode($info, 'KINT_IN_TWIG');
    $dump = $this->getAntiPatternsByCode($info, 'DUMP_IN_TWIG');
    $raw = $this->getAntiPatternsByCode($info, 'RAW_FILTER_CONTENT');

    $this->assertCount(1, $kint);
    $this->assertCount(1, $dump);
    $this->assertCount(1, $raw);

    $this->assertEquals(1, $kint[0]['line']);
    $this->assertEquals(2, $dump[0]['line']);
    $this->assertEquals(3, $raw[0]['line']);
  }

  /**
   * Tests detectAntiPatterns includes code context around issue.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsIncludesCodeContext(): void {
    $content = "<div>\n  <p>Before</p>\n  {{ kint(node) }}\n  <p>After</p>\n</div>";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'KINT_IN_TWIG');
    $this->assertCount(1, $patterns);
    $this->assertArrayHasKey('code_context', $patterns[0]);
    $this->assertArrayHasKey('lines', $patterns[0]['code_context']);
    $this->assertArrayHasKey('highlight_line', $patterns[0]['code_context']);
    $this->assertEquals(3, $patterns[0]['code_context']['highlight_line']);
  }

  /**
   * Tests detectAntiPatterns does NOT flag drupal_entity outside loop.
   *
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testDetectAntiPatternsNplusOneOutsideLoopNotFlagged(): void {
    $content = "{{ drupal_entity('node', 5) }}\n{% for item in items %}\n  <p>{{ item.title }}</p>\n{% endfor %}";
    $info = $this->createTemplateInfoWithFile($content);

    $this->invokeProtectedMethod('detectAntiPatterns', [$content, &$info]);

    $patterns = $this->getAntiPatternsByCode($info, 'N_PLUS_ONE_IN_LOOP');
    $this->assertCount(0, $patterns);
  }

  /**
   * Tests extractFieldsUsed extracts content.field_name pattern.
   *
   * @covers ::extractFieldsUsed
   */
  public function testExtractFieldsUsedContentDotField(): void {
    $content = "<div>{{ content.field_body }}</div>\n<p>{{ content.field_image }}</p>";
    $info = $this->createEmptyTemplateInfo();

    $this->invokeProtectedMethod('extractFieldsUsed', [$content, &$info]);

    $this->assertContains('field_body', $info['fields_used']);
    $this->assertContains('field_image', $info['fields_used']);
  }

  /**
   * Tests extractFieldsUsed ignores fields in comments.
   *
   * @covers ::extractFieldsUsed
   */
  public function testExtractFieldsUsedIgnoresCommentedFields(): void {
    $content = "{# {{ content.field_hidden }} #}\n{{ content.field_visible }}";
    $info = $this->createEmptyTemplateInfo();

    $this->invokeProtectedMethod('extractFieldsUsed', [$content, &$info]);

    $this->assertContains('field_visible', $info['fields_used']);
    $this->assertNotContains('field_hidden', $info['fields_used']);
  }

  /**
   * Tests extractFieldsUsed detects direct field_* variables.
   *
   * @covers ::extractFieldsUsed
   */
  public function testExtractFieldsUsedDetectsDirectFieldVariables(): void {
    $content = "<div>{{ field_custom_var }}</div>";
    $info = $this->createEmptyTemplateInfo();

    $this->invokeProtectedMethod('extractFieldsUsed', [$content, &$info]);

    $this->assertContains('field_custom_var', $info['fields_used']);
  }

  /**
   * Tests getAuditChecks returns expected structure with all keys.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksReturnsExpectedStructure(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      'cache_bubbling',
      'anti_patterns',
      'field_sync',
      'theme_suggestions',
      'preprocess_antipatterns',
      'external_libraries',
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $check = $checks[$key];
      $this->assertArrayHasKey('label', $check);
      $this->assertArrayHasKey('description', $check);
      $this->assertArrayHasKey('affects_score', $check);
      $this->assertArrayHasKey('file_key', $check);
    }

    $this->assertTrue($checks['cache_bubbling']['affects_score']);
    $this->assertTrue($checks['anti_patterns']['affects_score']);
    $this->assertFalse($checks['theme_suggestions']['affects_score']);
    $this->assertFalse($checks['preprocess_antipatterns']['affects_score']);
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormReturnsFormElements(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('ignore_cache_analysis', $form);
    $this->assertArrayHasKey('ignore_anti_patterns', $form);
    $this->assertArrayHasKey('ignore_field_sync', $form);
    $this->assertArrayHasKey('ignore_theme_suggestions', $form);
    $this->assertArrayHasKey('ignore_preprocess_analysis', $form);
    $this->assertArrayHasKey('ignore_external_libraries', $form);

    foreach ($form as $element) {
      $this->assertEquals('checkbox', $element['#type']);
    }
  }

  /**
   * Tests buildCheckContent returns empty for unknown check_id.
   *
   * @covers ::buildCheckContent
   * @covers ::getCacheBubblingContent
   * @covers ::getAntiPatternsContent
   * @covers ::getFieldOptimizationContent
   * @covers ::getThemeSuggestionsContent
   * @covers ::getPreprocessAntiPatternsContent
   * @covers ::getExternalLibrariesContent
   */
  public function testBuildCheckContentReturnsEmptyForUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent('nonexistent', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests calculateScores with no issues produces perfect scores.
   *
   * @covers ::calculateScores
   * @covers ::calculateCacheBubblingScore
   * @covers ::calculateAntiPatternsScore
   * @covers ::calculateFieldOptimizationScore
   * @covers ::calculateExternalLibrariesScore
   */
  public function testCalculateScoresNoIssues(): void {
    $stats = [
      'templates_without_content' => 0,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $files = [
      'anti_patterns' => ['results' => []],
      'preprocess_antipatterns' => ['results' => []],
      'field_sync' => ['results' => []],
      'external_libraries' => ['results' => []],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$stats, $files]);

    $this->assertArrayHasKey('factors', $result);
    $factors = $result['factors'];

    $this->assertEquals(100, $factors['cache_bubbling']['score']);
    $this->assertEquals(100, $factors['anti_patterns']['score']);
    $this->assertEquals(100, $factors['field_optimization']['score']);
    $this->assertEquals(100, $factors['external_libraries']['score']);
  }

  /**
   * Tests calculateScores factor weights match SCORE_WEIGHTS constant.
   *
   * @covers ::calculateScores
   * @covers ::calculateCacheBubblingScore
   * @covers ::calculateAntiPatternsScore
   * @covers ::calculateFieldOptimizationScore
   * @covers ::calculateExternalLibrariesScore
   */
  public function testCalculateScoresWeightsMatchConstants(): void {
    $stats = [
      'templates_without_content' => 0,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $files = [
      'anti_patterns' => ['results' => []],
      'preprocess_antipatterns' => ['results' => []],
      'field_sync' => ['results' => []],
      'external_libraries' => ['results' => []],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$stats, $files]);

    $factors = $result['factors'];
    $this->assertEquals(30, $factors['cache_bubbling']['weight']);
    $this->assertEquals(40, $factors['anti_patterns']['weight']);
    $this->assertEquals(15, $factors['field_optimization']['weight']);
    $this->assertEquals(15, $factors['external_libraries']['weight']);

    $total_weight = array_sum(array_column($factors, 'weight'));
    $this->assertEquals(100, $total_weight);
  }

  /**
   * Tests getAntiPatternsByCode returns indexed array.
   *
   * @covers ::getAntiPatternsByCode
   */
  public function testGetAntiPatternsByCodeReturnsIndexedArray(): void {
    $patterns = $this->invokeProtectedMethod('getAntiPatternsByCode', []);

    $this->assertIsArray($patterns);
    $this->assertArrayHasKey('KINT_IN_TWIG', $patterns);
    $this->assertArrayHasKey('DUMP_IN_TWIG', $patterns);
  }

  /**
   * Tests getViewModeFields returns empty for non-existent config.
   *
   * @covers ::getViewModeFields
   */
  public function testGetViewModeFieldsNonExistent(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('isNew')->willReturn(TRUE);

    $this->configFactory->method('get')->willReturn($config);

    $fields = $this->invokeProtectedMethod('getViewModeFields', ['node', 'article', 'default']);

    $this->assertIsArray($fields);
    $this->assertEmpty($fields);
  }

  /**
   * Tests shouldSkipFile with file exclusions.
   *
   * @covers ::shouldSkipFile
   */
  public function testShouldSkipFileWithExclusions(): void {
    $pattern_config = ['file_exclude' => ['simplenews-', '.stories.twig']];

    $this->assertTrue($this->invokeProtectedMethod(
      'shouldSkipFile',
      ['templates/simplenews-newsletter.html.twig', $pattern_config],
    ));
    $this->assertTrue($this->invokeProtectedMethod(
      'shouldSkipFile',
      ['components/card.stories.twig', $pattern_config],
    ));
    $this->assertFalse($this->invokeProtectedMethod('shouldSkipFile', ['templates/node.html.twig', $pattern_config]));
  }

  /**
   * Tests shouldSkipContent with content exclusions.
   *
   * @covers ::shouldSkipContent
   */
  public function testShouldSkipContentWithExclusions(): void {
    $pattern_config = ['exclude' => ['application/ld+json', 'application/json']];

    $this->assertTrue($this->invokeProtectedMethod(
      'shouldSkipContent',
      ['<script type="application/ld+json">', $pattern_config],
    ));
    $this->assertFalse($this->invokeProtectedMethod('shouldSkipContent', ['<script>alert(1)</script>', $pattern_config]));
  }

  /**
   * Tests getScanDirectories with caching.
   *
   * @covers ::getScanDirectories
   */
  public function testGetScanDirectoriesReturnsArray(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('scan_directories')->willReturn("web/modules/custom\nweb/themes/custom");

    $this->configFactory->method('get')->with('audit.settings')->willReturn($config);

    $dirs = $this->invokeProtectedMethod('getScanDirectories', []);

    $this->assertIsArray($dirs);
    $dirs2 = $this->invokeProtectedMethod('getScanDirectories', []);
    $this->assertEquals($dirs, $dirs2);
  }

  /**
   * Tests getAntiPatternFix returns fix text.
   *
   * @covers ::getAntiPatternFix
   */
  public function testGetAntiPatternFixReturnsText(): void {
    $fix = $this->invokeProtectedMethod('getAntiPatternFix', ['KINT_IN_TWIG']);

    $this->assertNotNull($fix);
    $this->assertStringContainsString('kint', strtolower((string) $fix['solution']));
  }

  /**
   * Tests getAntiPatternFix returns null for unknown code.
   *
   * @covers ::getAntiPatternFix
   */
  public function testGetAntiPatternFixUnknownCode(): void {
    $fix = $this->invokeProtectedMethod('getAntiPatternFix', ['UNKNOWN_CODE']);

    $this->assertNull($fix);
  }

  /**
   * Tests getAntiPatternTags returns tags.
   *
   * @covers ::getAntiPatternTags
   */
  public function testGetAntiPatternTagsReturnsTags(): void {
    $tags = $this->invokeProtectedMethod('getAntiPatternTags', ['KINT_IN_TWIG']);

    $this->assertIsArray($tags);
    $this->assertContains('debug', $tags);
  }

  /**
   * Tests getAntiPatternTags returns empty for unknown code.
   *
   * @covers ::getAntiPatternTags
   */
  public function testGetAntiPatternTagsUnknownCode(): void {
    $tags = $this->invokeProtectedMethod('getAntiPatternTags', ['UNKNOWN_CODE']);

    $this->assertIsArray($tags);
    $this->assertEmpty($tags);
  }

  /**
   * Tests isInsideLicenseBlock returns false outside license block.
   *
   * @covers ::isInsideLicenseBlock
   * @covers ::checkLineForLicenseContext
   */
  public function testIsInsideLicenseBlockOutside(): void {
    $lines = [
      "my-library:",
      "  css:",
      "    theme:",
      "      https://example.com/style.css: {}",
    ];

    $isLicense = $this->invokeProtectedMethod('isInsideLicenseBlock', [$lines, 3]);

    $this->assertFalse($isLicense);
  }

  /**
   * Tests getCacheBubblingContent returns structure.
   *
   * @covers ::getCacheBubblingContent
   * @covers ::formatCacheBubblingIssue
   * @covers ::getCacheBubblingLabelAndFix
   */
  public function testGetCacheBubblingContentReturnsArray(): void {
    $files = [
      'cache_bubbling' => [
        'results' => [],
      ],
    ];

    $this->componentBuilder->method('buildIssueListFromResults')->willReturn(['test' => 'data']);

    $result = $this->invokeProtectedMethod('getCacheBubblingContent', [$files]);

    $this->assertIsArray($result);
  }

  /**
   * Tests getThemeSuggestionsContent returns structure.
   *
   * @covers ::getThemeSuggestionsContent
   * @covers ::buildThemeSuggestionRow
   * @covers ::formatSuggestionLines
   */
  public function testGetThemeSuggestionsContentReturnsArray(): void {
    $files = [
      'theme_suggestions' => ['results' => []],
    ];

    $this->componentBuilder->method('message')->willReturn(['type' => 'status']);

    $result = $this->invokeProtectedMethod('getThemeSuggestionsContent', [$files]);

    $this->assertIsArray($result);
  }

  /**
   * Tests analyzeAllTemplates returns array.
   *
   * @covers ::analyzeAllTemplates
   * @covers ::getScanDirectories
   * @covers ::findTwigFiles
   * @covers ::parseTemplateName
   * @covers ::normalizeEntityType
   * @covers ::isValidEntityType
   * @covers ::isViewMode
   * @covers ::analyzeContentUsage
   * @covers ::detectCommentedContent
   * @covers ::detectSingleLineCommentedContent
   * @covers ::detectMultilineCommentedContent
   * @covers ::detectContentVariableUsage
   * @covers ::extractFieldsUsed
   * @covers ::detectAntiPatterns
   * @covers ::processPatternForLine
   * @covers ::getCompiledPatterns
   * @covers ::shouldSkipFile
   * @covers ::shouldSkipContent
   * @covers ::extractCodeContext
   * @covers ::detectNplusOneInLoops
   * @covers ::detectMissingDocumentation
   */
  public function testAnalyzeAllTemplatesReturnsArray(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnMap([
      ['scan_directories', '', 'web/modules/custom'],
      ['exclude_patterns', '', ''],
    ]);

    $this->configFactory->method('get')->with('audit.settings')->willReturn($config);

    $tempDir = sys_get_temp_dir() . '/twig_test_' . uniqid();
    mkdir($tempDir, 0777, TRUE);
    mkdir($tempDir . '/templates', 0777, TRUE);
    file_put_contents($tempDir . '/templates/test.html.twig', '<div>{{ content }}</div>');

    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty('scanDirectories');
    $property->setValue($this->analyzer, [$tempDir]);

    $templates = $this->invokeProtectedMethod('analyzeAllTemplates', []);

    $this->assertIsArray($templates);

    unlink($tempDir . '/templates/test.html.twig');
    rmdir($tempDir . '/templates');
    rmdir($tempDir);
  }

  /**
   * Tests analyzeAllTemplates skips files matching the exclude patterns.
   *
   * @covers ::analyzeAllTemplates
   */
  public function testAnalyzeAllTemplatesHonorsExcludePatterns(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn($key) => match ($key) {
        'exclude_patterns' => '*/tests/*',
        default => NULL,
      });
    $this->configFactory->method('get')->with('audit.settings')->willReturn($config);

    $tempDir = sys_get_temp_dir() . '/twig_exclude_' . uniqid();
    mkdir($tempDir . '/templates', 0777, TRUE);
    mkdir($tempDir . '/tests', 0777, TRUE);
    file_put_contents($tempDir . '/templates/kept.html.twig', '<div>{{ content }}</div>');
    file_put_contents($tempDir . '/tests/skipped.html.twig', '<div>{{ content }}</div>');
    $this->setProtectedProperty('scanDirectories', [$tempDir]);

    try {
      $templates = $this->invokeProtectedMethod('analyzeAllTemplates', []);
      $this->assertCount(1, $templates);
      $this->assertStringNotContainsString('skipped', (string) json_encode($templates));
    }
    finally {
      unlink($tempDir . '/templates/kept.html.twig');
      unlink($tempDir . '/tests/skipped.html.twig');
      rmdir($tempDir . '/templates');
      rmdir($tempDir . '/tests');
      rmdir($tempDir);
    }
  }

  /**
   * Tests analyzeCacheBubbling returns structure.
   *
   * @covers ::analyzeCacheBubbling
   * @covers ::analyzeCacheBubblingTemplate
   */
  public function testAnalyzeCacheBubblingReturnsStructure(): void {
    $templates = [];

    $result = $this->invokeProtectedMethod('analyzeCacheBubbling', [$templates]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('stats', $result);
  }

  /**
   * Tests analyzeAntiPatterns returns structure.
   *
   * @covers ::analyzeAntiPatterns
   */
  public function testAnalyzeAntiPatternsReturnsStructure(): void {
    $templates = [
      'test.html.twig' => [
        'anti_patterns' => [
          [
            'pattern' => 'kint',
            'line' => 1,
            'code' => 'KINT_IN_TWIG',
            'message' => 'Debug function found',
            'severity' => 'error',
            'code_context' => [],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('analyzeAntiPatterns', [$templates]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
    $this->assertCount(1, $result['results']);
  }

  /**
   * Tests analyzeFieldSync returns structure.
   *
   * @covers ::analyzeFieldSync
   */
  public function testAnalyzeFieldSyncReturnsStructure(): void {
    $templates = [];

    $result = $this->invokeProtectedMethod('analyzeFieldSync', [$templates]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('stats', $result);
  }

  /**
   * Tests analyzeThemeSuggestions returns structure.
   *
   * @covers ::analyzeThemeSuggestions
   * @covers ::getScanDirectories
   * @covers ::findSuggestionFiles
   * @covers ::extractFunctionBody
   * @covers ::getLineNumber
   * @covers ::analyzeSuggestionLogic
   */
  public function testAnalyzeThemeSuggestionsReturnsStructure(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(fn(string $key) => $key === 'scan_directories' ? 'web/modules/custom' : NULL);

    $this->configFactory->method('get')->with('audit.settings')->willReturn($config);

    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty('scanDirectories');
    $property->setValue($this->analyzer, []);

    $result = $this->invokeProtectedMethod('analyzeThemeSuggestions', []);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * Tests analyzePreprocessAntiPatterns returns structure.
   *
   * @covers ::analyzePreprocessAntiPatterns
   * @covers ::getScanDirectories
   * @covers ::findSuggestionFiles
   * @covers ::extractFunctionBody
   * @covers ::getLineNumber
   * @covers ::scanPreprocessFunctions
   * @covers ::checkPreprocessFunctionBody
   * @covers ::extractCodeContext
   */
  public function testAnalyzePreprocessAntiPatternsReturnsStructure(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(fn(string $key) => $key === 'scan_directories' ? 'web/modules/custom' : NULL);

    $this->configFactory->method('get')->with('audit.settings')->willReturn($config);

    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty('scanDirectories');
    $property->setValue($this->analyzer, []);

    $result = $this->invokeProtectedMethod('analyzePreprocessAntiPatterns', []);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * Tests analyzeExternalLibraries returns structure.
   *
   * @covers ::analyzeExternalLibraries
   * @covers ::getScanDirectories
   * @covers ::findLibraryFiles
   * @covers ::addExternalLibraryResult
   * @covers ::detectAssetType
   * @covers ::isInsideLicenseBlock
   * @covers ::checkLineForLicenseContext
   * @covers ::parseLibraryFileForExternalAssets
   * @covers ::extractExternalAssetFromLine
   */
  public function testAnalyzeExternalLibrariesReturnsStructure(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(fn(string $key) => $key === 'scan_directories' ? 'web/modules/custom' : NULL);

    $this->configFactory->method('get')->with('audit.settings')->willReturn($config);

    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty('scanDirectories');
    $property->setValue($this->analyzer, []);

    $result = $this->invokeProtectedMethod('analyzeExternalLibraries', []);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * Tests findTwigFiles returns array.
   *
   * @covers ::findTwigFiles
   */
  public function testFindTwigFilesReturnsArray(): void {
    $tempDir = sys_get_temp_dir() . '/twig_find_test_' . uniqid();
    mkdir($tempDir, 0777, TRUE);
    file_put_contents($tempDir . '/test.html.twig', '<div>{{ content }}</div>');

    $files = $this->invokeProtectedMethod('findTwigFiles', [$tempDir]);

    $this->assertIsArray($files);
    $this->assertCount(1, $files);
    $this->assertStringContainsString('test.html.twig', $files[0]);

    unlink($tempDir . '/test.html.twig');
    rmdir($tempDir);
  }

  /**
   * Tests findSuggestionFiles returns array.
   *
   * @covers ::findSuggestionFiles
   */
  public function testFindSuggestionFilesReturnsArray(): void {
    $tempDir = sys_get_temp_dir() . '/suggestion_test_' . uniqid();
    mkdir($tempDir, 0777, TRUE);
    file_put_contents($tempDir . '/test.module', '<?php');

    $files = $this->invokeProtectedMethod('findSuggestionFiles', [$tempDir]);

    $this->assertIsArray($files);
    $this->assertCount(1, $files);
    $this->assertStringContainsString('test.module', $files[0]);

    unlink($tempDir . '/test.module');
    rmdir($tempDir);
  }

  /**
   * Tests findLibraryFiles returns array.
   *
   * @covers ::findLibraryFiles
   */
  public function testFindLibraryFilesReturnsArray(): void {
    $tempDir = sys_get_temp_dir() . '/library_test_' . uniqid();
    mkdir($tempDir, 0777, TRUE);
    file_put_contents($tempDir . '/test.libraries.yml', 'my-library:');

    $files = $this->invokeProtectedMethod('findLibraryFiles', [$tempDir]);

    $this->assertIsArray($files);
    $this->assertCount(1, $files);
    $this->assertStringContainsString('test.libraries.yml', $files[0]);

    unlink($tempDir . '/test.libraries.yml');
    rmdir($tempDir);
  }

  /**
   * Tests analyze() returns correct structure with no templates.
   *
   * @covers ::analyze
   * @covers ::analyzeAllTemplates
   * @covers ::runAnalysisSections
   * @covers ::calculateScores
   * @covers ::calculateCacheBubblingScore
   * @covers ::calculateAntiPatternsScore
   * @covers ::calculateFieldOptimizationScore
   * @covers ::calculateExternalLibrariesScore
   * @covers ::runCacheBubblingSection
   * @covers ::runAntiPatternsSection
   * @covers ::runFieldSyncSection
   * @covers ::runThemeSuggestionsSection
   * @covers ::runPreprocessSection
   * @covers ::runExternalLibrariesSection
   */
  public function testAnalyzeReturnsCorrectStructure(): void {
    $configFactory = $this->createMock(ConfigFactoryInterface::class);

    // Mock audit_twig.settings with all sections disabled.
    $twigConfig = $this->createMock(ImmutableConfig::class);
    $twigConfig->method('get')
      ->willReturn(TRUE);

    // Mock audit.settings for getScanDirectories.
    $auditConfig = $this->createMock(ImmutableConfig::class);
    $auditConfig->method('get')
      ->willReturn('');

    $configFactory->method('get')
      ->willReturnMap([
        ['audit_twig.settings', $twigConfig],
        ['audit.settings', $auditConfig],
      ]);

    $this->setProtectedProperty('configFactory', $configFactory);

    // Set scanDirectories to empty to avoid filesystem scanning.
    $this->setProtectedProperty('scanDirectories', []);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('score', $result);
    $this->assertIsArray($result['score']);
    $this->assertArrayHasKey('factors', $result['score']);
  }

  /**
   * Tests analyze() with templates but all analysis sections disabled.
   *
   * @covers ::analyze
   * @covers ::analyzeAllTemplates
   * @covers ::runAnalysisSections
   * @covers ::calculateScores
   * @covers ::calculateCacheBubblingScore
   * @covers ::calculateAntiPatternsScore
   * @covers ::calculateFieldOptimizationScore
   * @covers ::calculateExternalLibrariesScore
   * @covers ::runCacheBubblingSection
   * @covers ::runAntiPatternsSection
   * @covers ::runFieldSyncSection
   * @covers ::runThemeSuggestionsSection
   * @covers ::runPreprocessSection
   * @covers ::runExternalLibrariesSection
   */
  public function testAnalyzeWithAllSectionsDisabled(): void {
    $configFactory = $this->createMock(ConfigFactoryInterface::class);

    $twigConfig = $this->createMock(ImmutableConfig::class);
    $twigConfig->method('get')
      ->willReturnCallback(function (string $key) {
        $values = [
          'ignore_cache_analysis' => TRUE,
          'ignore_anti_patterns' => TRUE,
          'ignore_field_sync' => TRUE,
          'ignore_theme_suggestions' => TRUE,
          'ignore_preprocess_analysis' => TRUE,
          'ignore_external_libraries' => TRUE,
        ];
        return $values[$key] ?? TRUE;
      });

    $auditConfig = $this->createMock(ImmutableConfig::class);
    $auditConfig->method('get')
      ->willReturn('');

    $configFactory->method('get')
      ->willReturnMap([
        ['audit_twig.settings', $twigConfig],
        ['audit.settings', $auditConfig],
      ]);

    $this->setProtectedProperty('configFactory', $configFactory);
    $this->setProtectedProperty('scanDirectories', []);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('score', $result);
  }

  /**
   * Tests runAnalysisSections with all sections disabled.
   *
   * @covers ::runAnalysisSections
   * @covers ::runCacheBubblingSection
   * @covers ::runAntiPatternsSection
   * @covers ::runFieldSyncSection
   * @covers ::runThemeSuggestionsSection
   * @covers ::runPreprocessSection
   * @covers ::runExternalLibrariesSection
   */
  public function testRunAnalysisSectionsAllDisabled(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(function (string $key) {
        // Return TRUE for all ignore_* keys to disable all sections.
        return TRUE;
      });

    $stats = [
      'templates_without_content' => 0,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $templateAnalysis = [];
    $result = $this->invokeProtectedMethod('runAnalysisSections', [
      $config, $templateAnalysis, &$stats,
    ]);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests runAnalysisSections with all sections enabled but no templates.
   *
   * @covers ::runAnalysisSections
   * @covers ::runCacheBubblingSection
   * @covers ::runAntiPatternsSection
   * @covers ::runFieldSyncSection
   * @covers ::runThemeSuggestionsSection
   * @covers ::runPreprocessSection
   * @covers ::runExternalLibrariesSection
   * @covers ::analyzeCacheBubbling
   * @covers ::analyzeAntiPatterns
   * @covers ::analyzeFieldSync
   * @covers ::analyzeThemeSuggestions
   * @covers ::analyzePreprocessAntiPatterns
   * @covers ::analyzeExternalLibraries
   * @covers ::analyzeCacheBubblingTemplate
   * @covers ::getScanDirectories
   * @covers ::findSuggestionFiles
   * @covers ::findLibraryFiles
   * @covers ::parseLibraryFileForExternalAssets
   * @covers ::scanPreprocessFunctions
   */
  public function testRunAnalysisSectionsAllEnabledNoTemplates(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturn(FALSE);
    $this->configFactory->method('get')->with('audit.settings')->willReturn($config);

    // Set scanDirectories to an empty temp dir for file scanning sections.
    $tmpDir = sys_get_temp_dir() . '/audit_twig_sections_' . uniqid();
    mkdir($tmpDir, 0755, TRUE);
    $this->setProtectedProperty('scanDirectories', [$tmpDir]);

    $stats = [
      'templates_without_content' => 0,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];
    $templateAnalysis = [];
    $result = $this->invokeProtectedMethod('runAnalysisSections', [
      $config, $templateAnalysis, &$stats,
    ]);

    $this->assertIsArray($result);

    rmdir($tmpDir);
  }

  /**
   * Tests getCacheBubblingContent with errors.
   *
   * @covers ::getCacheBubblingContent
   * @covers ::formatCacheBubblingIssue
   * @covers ::getCacheBubblingLabelAndFix
   */
  public function testGetCacheBubblingContentWithErrors(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'markup']);

    $files = [
      'cache_bubbling' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'MISSING_CONTENT_RENDER',
            'message' => 'Template missing content render',
            'details' => [
              'file' => 'node--article.html.twig',
              'line' => 5,
              'entity_type' => 'node',
              'bundle' => 'article',
              'view_mode' => 'default',
              'fields_used' => ['field_body'],
            ],
          ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('getCacheBubblingContent', [$files]);
    $this->assertIsArray($result);
  }

  /**
   * Tests formatCacheBubblingIssue with commented content.
   *
   * @covers ::formatCacheBubblingIssue
   * @covers ::getCacheBubblingLabelAndFix
   */
  public function testFormatCacheBubblingIssueCommented(): void {
    $ui = $this->createMock(AuditComponentBuilder::class);
    $ui->method('buildIssueCodeSnippet')->willReturn([]);

    $item = [
      'severity' => 'error',
      'code' => 'COMMENTED_CONTENT_RENDER',
      'message' => 'Content is commented',
      'details' => [
        'file' => 'node--article.html.twig',
        'is_commented' => TRUE,
      ],
    ];

    $fixes = [
      'commented' => ['problem' => 'Fix commented content'],
      'documented' => ['problem' => 'Fix documented'],
      'missing' => ['problem' => 'Fix missing'],
    ];

    $result = $this->invokeProtectedMethod('formatCacheBubblingIssue', [$item, $ui, $fixes]);

    $this->assertEquals('error', $result['severity']);
    $this->assertEquals('COMMENTED_CONTENT_RENDER', $result['code']);
    $this->assertEquals('Template has {{ content }} commented out', $result['label']);
    $this->assertSame(['#theme' => 'audit_explanation', '#parts' => ['problem' => 'Fix commented content']], $result['description']);
    $this->assertArrayHasKey('tags', $result);
    $this->assertContains('cache', $result['tags']);
  }

  /**
   * Tests formatCacheBubblingIssue with documented but unused.
   *
   * @covers ::formatCacheBubblingIssue
   * @covers ::getCacheBubblingLabelAndFix
   */
  public function testFormatCacheBubblingIssueDocumented(): void {
    $ui = $this->createMock(AuditComponentBuilder::class);
    $ui->method('buildIssueCodeSnippet')->willReturn([]);

    $item = [
      'severity' => 'error',
      'code' => 'DOCUMENTED_CONTENT_NOT_USED',
      'message' => 'Documented but not used',
      'details' => [
        'file' => 'node--article.html.twig',
        'documented_but_unused' => TRUE,
      ],
    ];

    $fixes = [
      'commented' => ['problem' => 'Fix commented content'],
      'documented' => ['problem' => 'Fix documented'],
      'missing' => ['problem' => 'Fix missing'],
    ];

    $result = $this->invokeProtectedMethod('formatCacheBubblingIssue', [$item, $ui, $fixes]);

    $this->assertEquals('error', $result['severity']);
    $this->assertStringContainsString('documentation mentions {{ content }}', $result['label']);
    $this->assertSame(['problem' => 'Fix documented'], $result['description']['#parts']);
  }

  /**
   * Tests getCacheBubblingLabelAndFix with missing content.
   *
   * @covers ::getCacheBubblingLabelAndFix
   */
  public function testGetCacheBubblingLabelAndFixMissing(): void {
    $fixes = [
      'missing' => ['problem' => 'Fix missing content'],
      'commented' => ['problem' => 'Fix commented'],
      'documented' => ['problem' => 'Fix documented'],
    ];

    $details = ['file' => 'test.html.twig'];
    $result = $this->invokeProtectedMethod('getCacheBubblingLabelAndFix', [$details, $fixes]);

    $this->assertEquals('Template accesses fields without {{ content }}', $result[0]);
    $this->assertSame(['problem' => 'Fix missing content'], $result[1]);
  }

  /**
   * Tests buildAntiPatternItem with preprocess antipattern.
   *
   * @covers ::buildAntiPatternItem
   * @covers ::getAntiPatternFix
   * @covers ::getAntiPatternTags
   */
  public function testBuildAntiPatternItemPreprocess(): void {
    $ui = $this->createMock(AuditComponentBuilder::class);
    $ui->method('normalizeSeverity')->willReturnArgument(0);
    $ui->method('buildIssueCodeSnippet')->willReturn([]);

    $item = [
      'severity' => 'error',
      'code' => 'DRUPAL_RENDER_IN_PREPROCESS',
      'message' => 'drupal_render() in preprocess',
      'details' => [
        'file' => 'mytheme.theme',
        'line' => 10,
        'function' => 'mytheme_preprocess_node',
      ],
    ];

    $result = $this->invokeProtectedMethod('buildAntiPatternItem', [$item, $ui]);

    $this->assertEquals('error', $result['severity']);
    $this->assertEquals('DRUPAL_RENDER_IN_PREPROCESS', $result['code']);
    // Preprocess codes do not have tags in ANTI_PATTERNS array.
  }

  /**
   * Tests buildPreprocessAntiPatternItem.
   *
   * @covers ::buildPreprocessAntiPatternItem
   * @covers ::getPreprocessAntiPatternFix
   * @covers ::buildPreprocessAntiPatternLabel
   */
  public function testBuildPreprocessAntiPatternItem(): void {
    $ui = $this->createMock(AuditComponentBuilder::class);
    $ui->method('normalizeSeverity')->willReturnArgument(0);
    $ui->method('buildIssueCodeSnippet')->willReturn([]);

    $item = [
      'severity' => 'error',
      'code' => 'KINT_IN_PREPROCESS',
      'message' => 'Debug function in preprocess',
      'details' => [
        'file' => 'mytheme.theme',
        'line' => 15,
        'function' => 'mytheme_preprocess_node',
      ],
    ];

    $result = $this->invokeProtectedMethod('buildPreprocessAntiPatternItem', [$item, $ui]);

    $this->assertEquals('error', $result['severity']);
    $this->assertEquals('KINT_IN_PREPROCESS', $result['code']);
    $this->assertStringContainsString('mytheme_preprocess_node', $result['label']);
    // Preprocess codes do not have tags in ANTI_PATTERNS array.
  }

  /**
   * Tests getPreprocessAntiPatternFix with unknown code.
   *
   * @covers ::getPreprocessAntiPatternFix
   */
  public function testGetPreprocessAntiPatternFixUnknown(): void {
    $result = $this->invokeProtectedMethod('getPreprocessAntiPatternFix', ['UNKNOWN_CODE', 'test_preprocess']);

    $this->assertSame(['problem', 'solution'], array_keys($result));
    $this->assertSame('Anti-pattern detected in preprocess function <code>test_preprocess</code>.', (string) $result['problem']);
  }

  /**
   * Tests buildPreprocessAntiPatternLabel without function.
   *
   * @covers ::buildPreprocessAntiPatternLabel
   */
  public function testBuildPreprocessAntiPatternLabelNoFunction(): void {
    $item = [
      'message' => 'Test message',
    ];

    $result = $this->invokeProtectedMethod('buildPreprocessAntiPatternLabel', [$item, '']);

    $this->assertEquals('Test message', $result);
  }

  /**
   * Tests buildFieldOptimizationItem for excludable field.
   *
   * @covers ::buildFieldOptimizationItem
   * @covers ::getFieldOptimizationFixes
   */
  public function testBuildFieldOptimizationItemExcludable(): void {
    $fixes = $this->invokeProtectedMethod('getFieldOptimizationFixes', []);

    $item = [
      'severity' => 'warning',
      'code' => 'FIELD_CONFIGURED_NOT_USED',
      'message' => 'Field not used',
      'details' => [
        'file' => 'node--article.html.twig',
        'field' => 'field_tags',
        'entity_type' => 'node',
        'bundle' => 'article',
        'view_mode' => 'default',
        'type' => 'excludable',
      ],
    ];

    $result = $this->invokeProtectedMethod('buildFieldOptimizationItem', [$item, $fixes]);

    $this->assertEquals('warning', $result['severity']);
    $this->assertEquals('FIELD_EXCLUDABLE', $result['code']);
    $this->assertStringContainsString('field_tags', (string) $result['label']);
    $this->assertContains('performance', $result['tags']);
    $this->assertSame($fixes['excludable'], $result['description']['#parts']);
  }

  /**
   * Tests buildFieldOptimizationItem for missing field.
   *
   * @covers ::buildFieldOptimizationItem
   * @covers ::getFieldOptimizationFixes
   */
  public function testBuildFieldOptimizationItemMissing(): void {
    $fixes = $this->invokeProtectedMethod('getFieldOptimizationFixes', []);

    $item = [
      'severity' => 'warning',
      'code' => 'FIELD_CONFIGURED_NOT_USED',
      'message' => 'Field not rendered',
      'details' => [
        'file' => 'node--article.html.twig',
        'field' => 'field_body',
        'entity_type' => 'node',
        'bundle' => 'article',
        'view_mode' => 'teaser',
        'type' => 'missing',
      ],
    ];

    $result = $this->invokeProtectedMethod('buildFieldOptimizationItem', [$item, $fixes]);

    $this->assertEquals('warning', $result['severity']);
    $this->assertEquals('FIELD_MISSING', $result['code']);
    $this->assertStringContainsString('field_body', (string) $result['label']);
    $this->assertContains('maintainability', $result['tags']);
  }

  /**
   * Tests buildFieldOptimizationItem for unknown field.
   *
   * @covers ::buildFieldOptimizationItem
   */
  public function testBuildFieldOptimizationItemUnknown(): void {
    $fixes = $this->invokeProtectedMethod('getFieldOptimizationFixes', []);

    $item = [
      'severity' => 'notice',
      'code' => 'FIELD_USED_NOT_CONFIGURED',
      'message' => 'Field used but not configured',
      'details' => [
        'file' => 'node--article.html.twig',
        'field' => 'field_unknown',
        'entity_type' => 'node',
        'bundle' => 'article',
        'view_mode' => 'default',
        'type' => 'unknown',
      ],
    ];

    $result = $this->invokeProtectedMethod('buildFieldOptimizationItem', [$item, $fixes]);

    $this->assertEquals('notice', $result['severity']);
    $this->assertEquals('FIELD_UNKNOWN', $result['code']);
    $this->assertStringContainsString('field_unknown', (string) $result['label']);
    $this->assertContains('maintainability', $result['tags']);
  }

  /**
   * Tests buildAssetUrlsSample with single asset.
   *
   * @covers ::buildAssetUrlsSample
   */
  public function testBuildAssetUrlsSampleSingle(): void {
    $assets = [
      ['url' => 'https://cdn.example.com/library.css'],
    ];

    $result = $this->invokeProtectedMethod('buildAssetUrlsSample', [$assets]);

    $this->assertStringContainsString('cdn.example.com', $result);
    $this->assertStringNotContainsString('more', $result);
  }

  /**
   * Tests buildAssetUrlsSample with exactly two assets.
   *
   * @covers ::buildAssetUrlsSample
   */
  public function testBuildAssetUrlsSampleTwo(): void {
    $assets = [
      ['url' => 'https://cdn1.example.com/lib1.js'],
      ['url' => 'https://cdn2.example.com/lib2.js'],
    ];

    $result = $this->invokeProtectedMethod('buildAssetUrlsSample', [$assets]);

    $this->assertStringContainsString('cdn1.example.com', $result);
    $this->assertStringContainsString('cdn2.example.com', $result);
    $this->assertStringNotContainsString('more', $result);
  }

  /**
   * Tests buildAssetUrlsSample with more than two assets shows "+X more".
   *
   * @covers ::buildAssetUrlsSample
   */
  public function testBuildAssetUrlsSampleMoreThanTwo(): void {
    $assets = [
      ['url' => 'https://cdn1.example.com/lib1.js'],
      ['url' => 'https://cdn2.example.com/lib2.js'],
      ['url' => 'https://cdn3.example.com/lib3.js'],
      ['url' => 'https://cdn4.example.com/lib4.js'],
    ];

    $result = $this->invokeProtectedMethod('buildAssetUrlsSample', [$assets]);

    $this->assertStringContainsString('cdn1.example.com', $result);
    $this->assertStringContainsString('cdn2.example.com', $result);
    $this->assertStringContainsString('+2 more', $result);
    $this->assertStringNotContainsString('cdn3.example.com', $result);
    $this->assertStringNotContainsString('cdn4.example.com', $result);
  }

  /**
   * Tests buildAssetUrlsSample with empty array.
   *
   * @covers ::buildAssetUrlsSample
   */
  public function testBuildAssetUrlsSampleEmpty(): void {
    $assets = [];

    $result = $this->invokeProtectedMethod('buildAssetUrlsSample', [$assets]);

    $this->assertEquals('', $result);
  }

  /**
   * Tests buildAssetUrlsSample handles URL without host.
   *
   * @covers ::buildAssetUrlsSample
   */
  public function testBuildAssetUrlsSampleNoHost(): void {
    $assets = [
      ['url' => '/local/path/file.css'],
    ];

    $result = $this->invokeProtectedMethod('buildAssetUrlsSample', [$assets]);

    $this->assertStringContainsString('/local/path/file.css', $result);
  }

  /**
   * Tests checkCommentedContentRender returns issue when applicable.
   *
   * @covers ::checkCommentedContentRender
   */
  public function testCheckCommentedContentRender(): void {
    $info = [
      'content_is_commented' => TRUE,
      'uses_full_content' => FALSE,
      'content_commented_line' => 5,
      'filename' => 'node--article.html.twig',
      'entity_type' => 'node',
      'bundle' => 'article',
      'view_mode' => 'teaser',
      'fields_used' => ['field_body'],
    ];

    $result = $this->invokeProtectedMethod('checkCommentedContentRender', [
      'themes/custom/mytheme/templates/node--article.html.twig',
      $info,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('commented', $result['type']);
    $this->assertArrayHasKey('result', $result);
    $this->assertEquals('error', $result['result']['severity']);
    $this->assertEquals('COMMENTED_CONTENT_RENDER', $result['result']['code']);
  }

  /**
   * Tests checkCommentedContentRender returns NULL when content not commented.
   *
   * @covers ::checkCommentedContentRender
   */
  public function testCheckCommentedContentRenderNotCommented(): void {
    $info = [
      'content_is_commented' => FALSE,
      'uses_full_content' => FALSE,
      'filename' => 'node.html.twig',
    ];

    $result = $this->invokeProtectedMethod('checkCommentedContentRender', [
      'templates/node.html.twig',
      $info,
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests checkCommentedContentRender returns NULL when uses full content.
   *
   * @covers ::checkCommentedContentRender
   */
  public function testCheckCommentedContentRenderUsesFullContent(): void {
    $info = [
      'content_is_commented' => TRUE,
      'uses_full_content' => TRUE,
      'filename' => 'node.html.twig',
    ];

    $result = $this->invokeProtectedMethod('checkCommentedContentRender', [
      'templates/node.html.twig',
      $info,
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests checkCommentedContentRender returns NULL when both conditions false.
   *
   * @covers ::checkCommentedContentRender
   */
  public function testCheckCommentedContentRenderBothFalse(): void {
    $info = [
      'content_is_commented' => FALSE,
      'uses_full_content' => TRUE,
      'filename' => 'node.html.twig',
    ];

    $result = $this->invokeProtectedMethod('checkCommentedContentRender', [
      'templates/node.html.twig',
      $info,
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests checkDocumentedContentNotUsed returns issue when applicable.
   *
   * @covers ::checkDocumentedContentNotUsed
   */
  public function testCheckDocumentedContentNotUsed(): void {
    $info = [
      'content_in_documentation' => TRUE,
      'uses_full_content' => FALSE,
      'filename' => 'node--article.html.twig',
      'entity_type' => 'node',
      'bundle' => 'article',
      'view_mode' => 'default',
      'fields_used' => ['field_image'],
    ];

    $result = $this->invokeProtectedMethod('checkDocumentedContentNotUsed', [
      'themes/custom/mytheme/templates/node--article.html.twig',
      $info,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('without', $result['type']);
    $this->assertArrayHasKey('result', $result);
    $this->assertEquals('error', $result['result']['severity']);
    $this->assertEquals('DOCUMENTED_CONTENT_NOT_USED', $result['result']['code']);
  }

  /**
   * Tests checkDocumentedContentNotUsed returns NULL when not in documentation.
   *
   * @covers ::checkDocumentedContentNotUsed
   */
  public function testCheckDocumentedContentNotUsedNotDocumented(): void {
    $info = [
      'content_in_documentation' => FALSE,
      'uses_full_content' => FALSE,
      'filename' => 'node.html.twig',
    ];

    $result = $this->invokeProtectedMethod('checkDocumentedContentNotUsed', [
      'templates/node.html.twig',
      $info,
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests checkDocumentedContentNotUsed returns NULL when uses full content.
   *
   * @covers ::checkDocumentedContentNotUsed
   */
  public function testCheckDocumentedContentNotUsedUsesContent(): void {
    $info = [
      'content_in_documentation' => TRUE,
      'uses_full_content' => TRUE,
      'filename' => 'node.html.twig',
    ];

    $result = $this->invokeProtectedMethod('checkDocumentedContentNotUsed', [
      'templates/node.html.twig',
      $info,
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests checkMissingContentRender returns issue when applicable.
   *
   * @covers ::checkMissingContentRender
   */
  public function testCheckMissingContentRender(): void {
    $info = [
      'uses_full_content' => FALSE,
      'uses_individual_fields' => TRUE,
      'filename' => 'node--article.html.twig',
      'entity_type' => 'node',
      'bundle' => 'article',
      'view_mode' => 'teaser',
      'fields_used' => ['field_image', 'field_body'],
    ];

    $result = $this->invokeProtectedMethod('checkMissingContentRender', [
      'themes/custom/mytheme/templates/node--article.html.twig',
      $info,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('without', $result['type']);
    $this->assertArrayHasKey('result', $result);
    $this->assertEquals('error', $result['result']['severity']);
    $this->assertEquals('MISSING_CONTENT_RENDER', $result['result']['code']);
  }

  /**
   * Tests checkMissingContentRender returns NULL when uses full content.
   *
   * @covers ::checkMissingContentRender
   */
  public function testCheckMissingContentRenderUsesFullContent(): void {
    $info = [
      'uses_full_content' => TRUE,
      'uses_individual_fields' => TRUE,
      'filename' => 'node.html.twig',
    ];

    $result = $this->invokeProtectedMethod('checkMissingContentRender', [
      'templates/node.html.twig',
      $info,
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests checkMissingContentRender returns NULL when no individual fields.
   *
   * @covers ::checkMissingContentRender
   */
  public function testCheckMissingContentRenderNoFields(): void {
    $info = [
      'uses_full_content' => FALSE,
      'uses_individual_fields' => FALSE,
      'filename' => 'node.html.twig',
    ];

    $result = $this->invokeProtectedMethod('checkMissingContentRender', [
      'templates/node.html.twig',
      $info,
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests checkMissingContentRender returns NULL when both conditions true.
   *
   * @covers ::checkMissingContentRender
   */
  public function testCheckMissingContentRenderBothConditions(): void {
    $info = [
      'uses_full_content' => TRUE,
      'uses_individual_fields' => FALSE,
      'filename' => 'node.html.twig',
    ];

    $result = $this->invokeProtectedMethod('checkMissingContentRender', [
      'templates/node.html.twig',
      $info,
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests that external library messages and labels are plain text.
   *
   * Translated placeholders are escaped for HTML; the stored message and
   * the issue label must hold the characters, so they are escaped exactly
   * once when rendered.
   *
   * @covers ::addExternalLibraryResult
   * @covers ::buildExternalLibraryLabel
   */
  public function testExternalLibraryTextIsPlain(): void {
    $library = 'my_theme/ext&"lib\'<x';
    $assets = [['type' => 'css', 'url' => 'https://cdn.example.com/a.css']];
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $warnings = 0;
    $args = [&$results, &$warnings, 'my_theme.libraries.yml', $library, $assets];
    $this->invokeProtectedMethod('addExternalLibraryResult', $args);

    $this->assertSame('Library "my_theme/ext&"lib\'<x" loads 1 external assets (1 CSS) - consider hosting locally', $results[0]['message']);

    $label = $this->invokeProtectedMethod('buildExternalLibraryLabel', [$library, [['type' => 'js', 'url' => 'a&b<c']]]);
    $this->assertSame('Library "my_theme/ext&"lib\'<x" loads 1 external asset: a&b<c', $label);
  }

}
