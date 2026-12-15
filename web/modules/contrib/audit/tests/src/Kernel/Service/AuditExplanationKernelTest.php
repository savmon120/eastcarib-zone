<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel\Service;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the explanation component of the audit UI.
 *
 * @coversDefaultClass \Drupal\audit\Service\AuditComponentBuilder
 * @group audit
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditExplanationKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'audit'];

  /**
   * Tests the structure, labels and escaping of an explanation.
   *
   * @covers ::explanation
   */
  public function testExplanationRendering(): void {
    $build = \Drupal::service('audit.component_builder')->explanation([
      'problem' => new TranslatableMarkup('Queries in <code>@file</code> run on every request.', ['@file' => 'node.html.twig']),
      'solution' => 'Plain <b>text</b> is escaped.',
      'solutions' => ['First option.', new TranslatableMarkup('Second <em>option</em>.')],
      'details' => ['Bundle:' => '<img src=x>'],
      'example' => "\$x = '<p>';",
      ['label' => 'Custom:', 'text' => 'Explicit section.'],
    ]);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('<p><strong>Problem:</strong> Queries in <code>node.html.twig</code> run on every request.</p>', $html);
    $this->assertStringContainsString('<strong>Solution:</strong> Plain &lt;b&gt;text&lt;/b&gt; is escaped.', $html);
    $this->assertStringContainsString('<li>Second <em>option</em>.</li>', $html);
    $this->assertStringContainsString('<li><strong>Bundle:</strong> &lt;img src=x&gt;</li>', $html);
    $this->assertStringContainsString('<code>$x = &#039;&lt;p&gt;&#039;;</code>', $html);
    $this->assertStringContainsString('<p><strong>Custom:</strong> Explicit section.</p>', $html);
  }

}
