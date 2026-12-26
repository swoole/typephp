--TEST--
Std methods: vector removal, copy, fixed-width storage and lookup
--FILE--
<?php
class Record {
    public int $value = 1;
}
function main(): void {
    $record = new Record();
    $records = std::vector<Record>();
    $records[] = $record;
    $snapshot = $records->copy();
    var_dump($snapshot->contains(new Record()), $snapshot->contains($record));
    $first = $snapshot->pop();
    $first->value = 9;
    var_dump($records->getOrDefault(0, new Record())->value, $snapshot->isEmpty());
    $v = std::vector<uint16>([10, 20, 30]);
    $copy = $v->copy();
    var_dump($v->count(), $v->isEmpty(), $v->keyExists(-1), $v->keyExists(2));
    var_dump($v->contains(20), $v->getOrDefault(3, 99));
    var_dump($v->remove(1), $v[1], $v->pop(), $copy->count(), $copy[1]);
    try { $v->remove(-1); } catch (OutOfBoundsException $e) { echo "negative\n"; }
    try { $v->remove(1); } catch (OutOfBoundsException $e) { echo "end\n"; }
    var_dump($v->pop(), $v->isEmpty());
    try { $v->pop(); } catch (UnderflowException $e) { echo "empty\n"; }

    $bits = std::vector<bool>([true, false]);
    var_dump($bits->contains(false), $bits->getOrDefault(9, true), $bits->remove(0), $bits->pop());

    $m = std::map<uint8, float32>();
    $m[257] = 1.5;
    $other = $m->copy();
    $other->clear();
    var_dump($m->keyExists(1), $m->contains(1.5), $m->getOrDefault(257, 0.0));
    var_dump($m->getOrDefault(2, 4.5), $m->count(), $other->isEmpty());

    $sorted = std::orderedMap<string, int8>(['a' => -2]);
    $saved = $sorted->copy();
    unset($sorted['a']);
    var_dump($saved->contains(-2), $sorted->isEmpty(), $saved->getOrDefault('a', 7));

    $fixed = std::array<int32, 2>([2, 4]);
    $before = $fixed->copy();
    $fixed->clear();
    var_dump($fixed->isEmpty(), $fixed->count(), $fixed->keyExists(2), $fixed->contains(0));
    var_dump($before->getOrDefault(1, -1), $before->getOrDefault(-1, 5));
}
?>
--EXPECT--
bool(false)
bool(true)
int(9)
bool(true)
int(3)
bool(false)
bool(false)
bool(true)
bool(true)
int(99)
int(20)
int(30)
int(30)
int(3)
int(20)
negative
end
int(10)
bool(true)
empty
bool(true)
bool(true)
bool(true)
bool(false)
bool(true)
bool(true)
float(1.5)
float(4.5)
int(1)
bool(true)
bool(true)
bool(true)
int(-2)
bool(false)
int(2)
bool(false)
bool(true)
int(4)
int(5)
