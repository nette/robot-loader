<?php declare(strict_types=1);

/**
 * Test: Nette\Loaders\RobotLoader and conditional classes in the alternative syntax.
 */

use Nette\Loaders\RobotLoader;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


$loader = new RobotLoader;
$loader->addDirectory(__DIR__ . '/file/alternative.syntax.php');
$loader->rebuild();

Assert::same(['AfterAlternativeSyntax', 'AfterOtherColons'], array_keys($loader->getIndexedClasses()));
