<?php declare(strict_types=1);

$a = "}$foo}";

class AfterBraces
{
	public function fn()
	{
		return "$foo{" . "{$foo}}" . "${foo}";
	}
}

class AfterBracesInMethod
{
}
