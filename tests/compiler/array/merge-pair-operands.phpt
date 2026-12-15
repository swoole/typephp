--TEST--
Array merge preserves key order, snapshots, literal bindings and copy-on-write
--FILE--
<?php
declare(strict_types=1);

final class MergeFields {
    public array $items = ['old'];

    public function __get(string $key): array {
        echo "read ", $key, "\n";
        $this->items = ['new'];
        return [9 => 'extra'];
    }
}

function fromFields(mixed $fields): void {
    echo json_encode(array_merge($fields->items, $fields->extra)), "\n";
    echo json_encode(array_merge($fields->extra, $fields->items)), "\n";
}

function fromValues(mixed $left, mixed $right): array {
    return array_merge($left, $right);
}

function fromConstants(): array {
    $a = ['k' => 1, 9 => 'A', 'nested' => [7]];
    $b = [2 => 'B', 'k' => 2, '01' => 'kept'];
    $out = [];
    for ($i = 0; $i < 3; $i++) {
        $out[] = array_merge($a, $b);
    }
    $out[0]['nested'][0] = 5;
    return [$out[0], $out[1]];
}

function mutate(array &$data): void { $data['k'] = 'after'; }

function main(): void {
    fromFields(new MergeFields());
    echo json_encode(fromConstants()), "\n";
    $a = ['k' => 'before'];
    mutate($a);
    echo json_encode(array_merge($a, ['n' => true])), "\n";
    $left = [9 => 'x', 2 => 'y', 'k' => 1];
    unset($left[2]);
    $result = fromValues($left, ['k' => 2, -3 => 'z']);
    $result[] = 'end';
    echo json_encode($result), "\n";
    $tail = ['a', 'b', 'c'];
    unset($tail[2]);
    $copy = fromValues([], $tail);
    $copy[] = 'd';
    echo json_encode($copy), "\n";
    foreach ([[null, []], [[], 1]] as $pair) {
        try { fromValues($pair[0], $pair[1]); } catch (TypeError $e) { echo "type error\n"; }
    }
}
?>
--EXPECT--
read extra
["old","extra"]
read extra
["extra","new"]
[{"k":2,"0":"A","nested":[5],"1":"B","01":"kept"},{"k":2,"0":"A","nested":[7],"1":"B","01":"kept"}]
{"k":"after","n":true}
{"0":"x","k":2,"1":"z","2":"end"}
{"0":"a","1":"b","3":"d"}
type error
type error
