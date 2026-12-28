<?php declare(strict_types=1);

/**
 * Test: Nette\Loaders\RobotLoader and errors in scanned files.
 */

use Nette\Loaders\RobotLoader;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


$file = getTempDir() . '/file.php';

foreach ([
	ParseError::class => '<?php class A { function }',
	CompileError::class => '<?php class A { public public $a; }',
] as $class => $code) {
	file_put_contents($file, $code);

	$loader = new RobotLoader;
	$loader->addDirectory($file);
	$e = Assert::exception($loader->rebuild(...), $class);
	Assert::same($file, $e->getFile());

	$loader->reportParseErrors(false);
	$loader->rebuild();
	Assert::same([], $loader->getIndexedClasses());
}
