<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the default config of the starterkit is valid.
 *
 * Subthemes generated from the starterkit install this config as it is. Tools
 * that validate config, like Drupal Canvas, fail on invalid values.
 *
 * @todo Remove #[IgnoreDeprecations] once the .theme files are no longer
 *   deprecated in Drupal 11.5, see
 *   https://www.drupal.org/project/radix/issues/3631200.
 */
#[Group('radix')]
#[RunTestsInSeparateProcesses]
#[IgnoreDeprecations]
final class StarterkitConfigValidationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'block', 'user'];

  /**
   * Tests a config file of the starterkit.
   */
  #[DataProvider('configFileProvider')]
  public function testConfigIsValid(string $file): void {
    // The menus the blocks depend on.
    $this->installConfig(['system']);
    // Subthemes have the regions of Radix, so the blocks are validated
    // against Radix instead of a generated subtheme.
    $this->container->get('theme_installer')->install(['radix']);
    $name = str_replace('radix_starterkit', 'radix', basename($file, '.yml'));
    $data = Yaml::decode(str_replace('radix_starterkit', 'radix', (string) file_get_contents($file)));
    // A UUID is added when the config is installed.
    $data['uuid'] = $this->container->get('uuid')->generate();

    $typedConfig = $this->container->get('config.typed');
    self::assertTrue($typedConfig->hasConfigSchema($name), "$name has a config schema.");
    $messages = [];
    foreach ($typedConfig->createFromNameAndData($name, $data)->validate() as $violation) {
      $messages[] = $violation->getPropertyPath() . ': ' . strip_tags((string) $violation->getMessage());
    }
    self::assertSame([], $messages);
  }

  /**
   * Provides the config files of the starterkit.
   *
   * @return \Generator<string, array{string}>
   *   The absolute paths of the files, keyed by their file names.
   */
  public static function configFileProvider(): \Generator {
    $directory = dirname(__DIR__, 3) . '/src/kits/radix_starterkit/config';
    foreach (glob($directory . '/{install,optional}/*.yml', GLOB_BRACE) ?: [] as $file) {
      yield basename($file) => [$file];
    }
  }

}
