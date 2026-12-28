<?php declare(strict_types=1);

if (!(class_exists('InIf') || interface_exists('InIf'))) /* : */ :
	class InIf
	{
	}

	foreach ([] as $item):
		class InForeach
		{
		}
	endforeach;

	if (true) {
	}

	class InIfAfterBlocks
	{
	}
else:
	class InElse
	{
	}
endif;

class AfterAlternativeSyntax
{
	public function if(int $a): int
	{
		if ($a) {
			return $a ? ($a) : 1;
		}
	}
}

do {
} while (false);

class AfterOtherColons
{
}
