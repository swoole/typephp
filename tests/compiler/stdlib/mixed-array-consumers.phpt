--TEST--
Mixed field and array consumers preserve snapshots, references, getter counts and errors
--FILE--
<?php
declare(strict_types=1);

final class SequenceFields implements ArrayAccess {
    public function __get(string $name): mixed {
        echo $name, ' ';
        return ['k'=>'a', 3=>'b'];
    }
    public function offsetGet(mixed $offset): mixed {
        echo $offset, ' ';
        return 'a:b';
    }
    public function offsetExists(mixed $offset): bool { return true; }
    public function offsetSet(mixed $offset, mixed $value): void {}
    public function offsetUnset(mixed $offset): void {}
}
final class SequenceLabel {
    public function __toString(): string { echo "cast "; return 'label'; }
}
function fieldReads(mixed $row): void {
    echo implode('-', $row->items), ' ', json_encode(array_keys($row->items)), "\n";
    echo (int)is_string($row['s']), ' ', explode(':', $row['s'])[1], ' ', substr($row['s'], 2), "\n";
    echo str_replace('a', 'A', $row['s']), "\n";
}
function main(): void {
    fieldReads(new SequenceFields());
    $out = [];
    foreach ([['a'=>1, 3=>false, '01'=>new SequenceLabel()], []] as $v) {
        $out[] = array_keys($v);
        $out[] = implode(',', $v);
    }
    echo json_encode($out), "\n";
    foreach ([1, 'invalid', null] as $v) {
        try { echo json_encode(array_keys($v)); } catch (TypeError $e) { echo "keys "; }
        try { echo implode(',', $v); } catch (TypeError $e) { echo "join\n"; }
    }
    $rows = [['s'=>false], ['s'=>null], ['s'=>0], [], ['s'=>'a']];
    $selected = [];
    foreach ($rows as $row) {
        $selected[] = $row['s'] ?? 'x';
        echo (int)is_string($row['s'] ?? null);
    }
    echo ' ', json_encode($selected), "\n";
}
?>
--EXPECT--
items a-b items ["k",3]
s 1 s b s b
s A:b
cast [["a",3,"01"],"1,,label",[],""]
keys join
keys join
keys join
00001 [false,"x",0,"x","a"]
