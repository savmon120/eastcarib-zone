<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit;

/**
 * Reflection helpers for analyzer unit tests.
 *
 * Provides the two helpers every analyzer unit test needs: injecting mocked
 * services into protected properties and invoking protected methods. The
 * using class must expose the analyzer under test in an $analyzer property.
 */
trait AnalyzerReflectionTrait {

  /**
   * Sets a protected property on the analyzer.
   *
   * @param string $name
   *   The property name.
   * @param mixed $value
   *   The value to set.
   */
  protected function setProtectedProperty(string $name, mixed $value): void {
    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty($name);
    $property->setValue($this->analyzer, $value);
  }

  /**
   * Invokes a protected method on the analyzer.
   *
   * @param string $name
   *   The method name.
   * @param array<int, mixed> $args
   *   The method arguments.
   *
   * @return mixed
   *   The method return value.
   */
  protected function invokeProtectedMethod(string $name, array $args = []): mixed {
    $reflection = new \ReflectionClass($this->analyzer);
    $method = $reflection->getMethod($name);
    return $method->invokeArgs($this->analyzer, $args);
  }

}
