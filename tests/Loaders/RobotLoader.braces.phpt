<?php declare(strict_types=1);

/**
 * Test: Nette\Loaders\RobotLoader and braces inside strings.
 */

use Nette\Loaders\RobotLoader;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


$loader = new RobotLoader;
$loader->addDirectory(__DIR__ . '/file/braces.php');
$loader->rebuild();

Assert::same(['AfterBraces', 'AfterBracesInMethod'], array_keys($loader->getIndexedClasses()));
