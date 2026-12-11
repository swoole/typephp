--TEST--
foreach rejects invalid IteratorAggregate getIterator return values
--INI--
error_reporting=E_ALL
--FILE--
<?php

final class ArrayReturningAggregate implements IteratorAggregate
{
    public function getIterator()
    {
        return ['bad'];
    }
}

final class ObjectReturningAggregate implements IteratorAggregate
{
    public function getIterator()
    {
        return (object) ['bad' => true];
    }
}

final class NestedInvalidAggregate implements IteratorAggregate
{
    public function getIterator(): Traversable
    {
        return new ObjectReturningAggregate();
    }
}

function check(object $iterable): void
{
    try {
        foreach ($iterable as $value) {
            var_dump($value);
        }
    } catch (Throwable $e) {
        var_dump($e instanceof Exception);
        var_dump(str_contains($e->getMessage(), 'must be traversable or implement interface Iterator'));
    }
}

function main(): void
{
    check(new ArrayReturningAggregate());
    check(new ObjectReturningAggregate());
    check(new NestedInvalidAggregate());
}
?>
--EXPECTF--
Deprecated: Return type of ArrayReturningAggregate::getIterator() should either be compatible with IteratorAggregate::getIterator(): Traversable, or the #[\ReturnTypeWillChange] attribute should be used to temporarily suppress the notice in %s on line %d

Deprecated: Return type of ObjectReturningAggregate::getIterator() should either be compatible with IteratorAggregate::getIterator(): Traversable, or the #[\ReturnTypeWillChange] attribute should be used to temporarily suppress the notice in %s on line %d
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
