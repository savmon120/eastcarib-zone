<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_config_checks\Unit;

use Drupal\audit_config_checks\Hook\AuditConfigChecksHooks;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests AuditConfigChecksHooks::footerWeight().
 *
 * @group audit_config_checks
 */
#[Group('audit_config_checks')]
class ConfigChecksFooterWeightTest extends UnitTestCase {

  /**
   * The hooks under test.
   */
  protected AuditConfigChecksHooks $hooks;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->hooks = new AuditConfigChecksHooks(
      $this->createStub(ModuleHandlerInterface::class),
      $this->createStub(ConfigFactoryInterface::class),
      $this->createStub(UuidInterface::class),
    );
  }

  /**
   * Builds a navigation component.
   *
   * @param string $region
   *   The region.
   * @param array<string, mixed> $configuration
   *   The block configuration.
   * @param int|null $weight
   *   The weight, or NULL to omit it.
   *
   * @return array<string, mixed>
   *   The component.
   */
  protected function component(string $region, array $configuration = [], ?int $weight = NULL): array {
    $component = ['region' => $region, 'configuration' => $configuration];
    if ($weight !== NULL) {
      $component['weight'] = $weight;
    }
    return $component;
  }

  /**
   * Tests NULL when the summary block is already placed.
   */
  public function testAlreadyPlacedReturnsNull(): void {
    $sections = [[
      'components' => [
        'a' => $this->component('footer', ['uri' => 'internal:/admin/help'], 5),
        'b' => $this->component('footer', ['id' => 'audit_config_checks_summary'], 1),
      ],
    ],
    ];
    $this->assertNull($this->hooks->footerWeight($sections));
  }

  /**
   * Tests the weight goes right above Help; the last Help wins.
   */
  public function testWeightAboveHelp(): void {
    $sections = [[
      'components' => [
        'a' => $this->component('footer', ['uri' => 'internal:/admin/help'], 9),
        'b' => $this->component('footer', ['id' => 'other'], -10),
        'c' => $this->component('footer', ['uri' => 'internal:/admin/help'], 5),
      ],
    ],
    ];
    $this->assertSame(4, $this->hooks->footerWeight($sections));
  }

  /**
   * Tests the weight goes above every footer component without Help.
   */
  public function testWeightAboveLowestWithoutHelp(): void {
    $sections = [[
      'components' => [
        'a' => $this->component('footer', [], 3),
        'b' => $this->component('footer', [], -2),
        'c' => $this->component('footer', [], 7),
      ],
    ],
    ];
    $this->assertSame(-3, $this->hooks->footerWeight($sections));
  }

  /**
   * Tests no footer components gives 0.
   */
  public function testNoFooterComponentsReturnsZero(): void {
    $this->assertSame(0, $this->hooks->footerWeight([]));
    $this->assertSame(0, $this->hooks->footerWeight([['components' => []]]));
  }

  /**
   * Tests components of other regions are ignored.
   */
  public function testOtherRegionsIgnored(): void {
    $sections = [[
      'components' => [
        'a' => $this->component('content', ['uri' => 'internal:/admin/help'], -50),
        'b' => $this->component('content', [], -99),
        'c' => $this->component('footer', [], 4),
      ],
    ],
    ];
    $this->assertSame(3, $this->hooks->footerWeight($sections));
  }

  /**
   * Tests a missing weight counts as 0.
   */
  public function testMissingWeightCountsAsZero(): void {
    $sections = [[
      'components' => [
        'a' => $this->component('footer', []),
        'b' => $this->component('footer', [], 2),
      ],
    ],
    ];
    $this->assertSame(-1, $this->hooks->footerWeight($sections));

    $help = [[
      'components' => [
        'a' => $this->component('footer', ['uri' => 'internal:/admin/help']),
      ],
    ],
    ];
    $this->assertSame(-1, $this->hooks->footerWeight($help));
  }

}
