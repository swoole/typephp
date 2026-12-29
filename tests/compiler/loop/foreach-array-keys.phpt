--TEST--
Array key iteration preserves ordinals, early exits, value lifetimes and mutation snapshots
--FILE--
<?php
function indexedKeys(array $rows): void
{
    $out = [];
    foreach (array_keys($rows) as $i => $key) {
        if ($i === 1) continue;
        $out[] = [$i, $key, $rows[$key]];
        if ($i === 3) break;
    }
    echo json_encode([$out, $i, $key]), "\n";
}

function plainKeys(array $rows): void
{
    $out = [];
    foreach (array_keys($rows) as $key) {
        $out[] = $key;
    }
    echo json_encode($out), "\n";
}

function typedBindings(array $rows): void
{
    $i = -1;
    $key = 'before';
    foreach (array_keys($rows) as $i => $key) {}
    echo json_encode([$i, $key]), "\n";
}

class KeyLifetime
{
    public function __destruct()
    {
        echo 'drop|';
    }
}

function changingKeys(): void
{
    $rows = ['a' => new KeyLifetime(), 'b' => 2];
    foreach (array_keys($rows) as $key) {
        echo $key, '|';
        unset($rows[$key]);
        $rows['new'] = 3;
        echo 'done|';
    }
    echo "\n";
}

function main(): void
{
    $rows = [10, 20, 30, 40, 50, 60];
    unset($rows[1]);
    indexedKeys($rows);
    plainKeys($rows);
    $mixed = [-4 => 1, 'a' => 2, '08' => 3, 7 => 4, '' => 5];
    indexedKeys($mixed);
    plainKeys($mixed);
    plainKeys([]);
    typedBindings([]);
    typedBindings(['first' => 8, 'last' => 9]);
    changingKeys();
}
?>
--EXPECT--
[[[0,0,10],[2,3,40],[3,4,50]],3,4]
[0,2,3,4,5]
[[[0,-4,1],[2,"08",3],[3,7,4]],3,7]
[-4,"a","08",7,""]
[]
[-1,"before"]
[1,"last"]
a|drop|done|b|done|
