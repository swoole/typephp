--TEST--
Coalescing literal defaults preserves null, reference snapshots, and operand order
--FILE--
<?php
declare(strict_types=1);

function showPair(mixed $first, mixed $second): void {
    echo json_encode([$first, $second]), "\n";
}

function inspectDefaults(mixed $row, string $key, int $index): void {
    $all = [];
    $all[] = $row['v'] ?? [];
    $all[] = $row[$key] ?? 42;
    $all[] = $row[0] ?? 'none';
    $all[] = $row[$index] ?? false;
    $all[] = $row['0'] ?? null;
    $all[] = is_null($row['v'] ?? null);
    $all[] = is_numeric($row[$index] ?? null);
    $all[] = is_string($row->v ?? null);
    $all[] = (bool) ($row['v'] ?? true);
    if (!($row['v'] ?? false)) { $all[] = 'off'; }
    echo json_encode($all), "\n";
}

function readBeforeWrite(mixed $old, mixed $row): void {
    showPair($old ?? 1, $old = 'new');
    showPair($row['v'] ?? null, $row['v'] = 'changed');
    $row['v'] = $row['v'] ?? [];
    $row[] = $row['v'] ?? null;
    echo json_encode($row), "\n";
}

function snapshot(mixed $value): void {
    $rows = [['v' => &$value]];
    foreach ($rows as $row) {
        $copy = $row['v'] ?? 'missing';
        $value = 9;
        showPair($copy, $row['v'] ?? null);
    }
}

function main(): void {
    inspectDefaults([], 'v', 0);
    foreach ([null, 0, false, '', '0', '01', 9, [7]] as $v) {
        inspectDefaults(['v' => $v, 0 => $v], 'v', 0);
    }
    readBeforeWrite('before', ['v' => 3]);
    snapshot('old');
}
?>
--EXPECT--
[[],42,"none",false,null,true,false,false,true,"off"]
[[],42,"none",false,null,true,false,false,true,"off"]
[0,0,0,0,0,false,true,false,false,"off"]
[false,false,false,false,false,false,false,false,false,"off"]
["","","","","",false,false,false,false,"off"]
["0","0","0","0","0",false,true,false,false,"off"]
["01","01","01","01","01",false,true,false,true]
[9,9,9,9,9,false,true,false,true]
[[7],[7],[7],[7],[7],false,false,false,true]
["before","new"]
[3,"changed"]
{"v":"changed","0":"changed"}
["old",9]
