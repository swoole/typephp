--TEST--
String dimension stores keep snapshots, reference types, key normalization and ArrayAccess behavior
--FILE--
<?php
declare(strict_types=1);

final class StringSlotBag implements ArrayAccess {
    public function offsetExists(mixed $offset): bool { return false; }
    public function offsetGet(mixed $offset): mixed { throw new Exception('unexpected read'); }
    public function offsetSet(mixed $offset, mixed $value): void {
        echo "set ", json_encode([$offset, $value]), "\n";
    }
    public function offsetUnset(mixed $offset): void {}
}

final class StringSlotHolder {
    public string $name = 'old';
}

function writeSlots(mixed $a, mixed $key, mixed $value): mixed {
    $a['name'] = $value;
    $a[$key] = 'changed';
    return $a;
}

function fillSlots(array $a, string $key, string $value): array {
    $a['first'] = $a[0];
    $a[0] = 'replaced';
    $a[$key] = $value;
    $a['01'] = true;
    $a["a\0b"] = 2.5;
    $a['nil'] = null;
    $a['self'] = $a;
    return $a;
}

function main(): void {
    $original = ['before'];
    $copy = fillSlots($original, '1', 'one');
    echo json_encode([$original, $copy['self']]), "\n";
    echo json_encode(writeSlots([], '01', 'abc')), "\n";
    echo json_encode(writeSlots([], '2', false)), "\n";
    echo json_encode(writeSlots([], -1, null)), "\n";
    writeSlots(new StringSlotBag(), '2', 'new');
    $holder = new StringSlotHolder();
    $refs = [];
    $refs['name'] =& $holder->name;
    $result = writeSlots($refs, 'other', 'updated');
    echo json_encode([$refs, $result, $holder->name]), "\n";
    try {
        writeSlots($refs, 'other', []);
    } catch (TypeError $e) {
        echo "rejected ", $holder->name, "\n";
    }
}
?>
--EXPECT--
[["before"],{"0":"replaced","first":"before","1":"one","01":true,"a\u0000b":2.5,"nil":null}]
{"name":"abc","01":"changed"}
{"name":false,"2":"changed"}
{"name":null,"-1":"changed"}
set ["name","new"]
set ["2","changed"]
[{"name":"updated"},{"name":"updated","other":"changed"},"updated"]
rejected updated
