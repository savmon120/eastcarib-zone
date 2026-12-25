<?php

declare(strict_types=1);

// Lightweight bootstrap for module unit tests without Drupal core-dev.
$root = dirname(__DIR__, 5);
$loader = require $root . '/vendor/autoload.php';
$loader->addPsr4('Drupal\\fir_bookings\\', dirname(__DIR__) . '/src');