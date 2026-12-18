--TEST--
Inferred closure results preserve nullable object returns across Zend calls
--FILE--
<?php
class Result
{
    public static function find(bool $found): ?self
    {
        return $found ? new self() : null;
    }
}

function invokeResult(callable $callback): mixed
{
    return $callback();
}

function main(): void
{
    var_dump(invokeResult(static fn () => Result::find(false)));
    var_dump(invokeResult(static function () {
        $value = Result::find(false);
        return $value;
    }));
    var_dump(invokeResult(static fn () => Result::find(true)) instanceof Result);
}
?>
--EXPECT--
NULL
NULL
bool(true)
