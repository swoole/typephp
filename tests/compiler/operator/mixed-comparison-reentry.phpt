--TEST--
Mixed comparisons read getters and ArrayAccess once and own values during reentrant conversions
--FILE--
<?php
declare(strict_types=1);

final class ComparisonSource implements ArrayAccess {
    public int $reads = 0;
    public mixed $val;
    public function __get(string $name): mixed {
        ++$this->reads;
        if ($name === 'bad') { throw new RuntimeException('read error'); }
        return $this->val;
    }
    public function offsetGet(mixed $offset): mixed { ++$this->reads; return $this->val; }
    public function offsetExists(mixed $offset): bool { throw new RuntimeException('unexpected isset'); }
    public function offsetSet(mixed $offset, mixed $value): void {}
    public function offsetUnset(mixed $offset): void {}
}

final class ChangingText {
    public function __construct(public ComparisonSource $owner, public bool $fail) {}
    public function __toString(): string {
        $this->owner->val = 'replaced';
        echo "convert\n";
        if ($this->fail) { throw new RuntimeException('conversion error'); }
        return '01';
    }
}

function probeComparisons(mixed $obj, string $needle): void {
    var_dump($obj->name == '01', 7 !== $obj['key'], false === $obj->name, null !== $obj['key']);
    try { var_dump(0 == $obj->bad); }
    catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    echo $obj->reads, "\n";
    $obj->val = new ChangingText($obj, false);
    var_dump($obj->val == $needle, $obj->val);
    $obj->val = new ChangingText($obj, true);
    try { var_dump($needle != $obj['key']); }
    catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    echo $obj->val, ' ', $obj->reads, "\n";
}

function main(): void {
    $source = new ComparisonSource();
    $source->val = 1;
    probeComparisons($source, '01');
}
?>
--EXPECT--
bool(true)
bool(true)
bool(false)
bool(true)
read error
5
convert
bool(true)
string(8) "replaced"
convert
conversion error
replaced 6
