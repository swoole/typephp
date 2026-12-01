--TEST--
ArrayAccess append writes use offsetSet and nested append receivers preserve object values
--FILE--
<?php
class AppendReceiver implements ArrayAccess, Countable
{
    public mixed $nested;
    public array $calls = [];
    public function __construct(mixed $nested) { $this->nested = $nested; }
    public function count(): int { throw new RuntimeException('count must not be called'); }
    public function offsetExists(mixed $offset): bool { return false; }
    public function offsetGet(mixed $offset): mixed {
        $this->calls[] = 'get:' . get_debug_type($offset);
        return $this->nested;
    }
    public function offsetSet(mixed $offset, mixed $value): void {
        throw new RuntimeException('outer offsetSet must not be called');
    }
    public function offsetUnset(mixed $offset): void {}
}
function appendValue(ArrayAccess $target, mixed $value): void { $target[] = $value; }
function main(): void
{
    $nested = new ArrayObject([100 => 'old']);
    $outer = new AppendReceiver($nested);
    $outer[]['key'] = 'named';
    $outer[][] = 'appended';
    echo json_encode($nested->getArrayCopy()), "\n";
    echo json_encode($outer->calls), "\n";
    appendValue($nested, 'direct');
    [$nested[]] = ['destructured'];
    echo json_encode($nested->getArrayCopy()), "\n";
}
?>
--EXPECT--
{"100":"old","key":"named","101":"appended"}
["get:null","get:null"]
{"100":"old","key":"named","101":"appended","102":"direct","103":"destructured"}
