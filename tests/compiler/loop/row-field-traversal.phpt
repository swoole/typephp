--TEST--
Foreach row operations preserve final bindings, early exits, snapshots and partial failures
--FILE--
<?php
declare(strict_types=1);

function inspectRows(array $rows, int $needle): void
{
    $total = 2;
    foreach ($rows as $row) {
        $total += $row['value'];
    }
    echo $total, '/', $row['id'], ' ';

    $found = -1;
    foreach ($rows as $row) {
        if ($needle === $row['id']) {
            $found = $row['value'];
            break;
        }
    }
    echo $found, '/', $row['id'], ' ';

    $index = [];
    foreach ($rows as $row) {
        $index[$row['id']] = $row['value'];
    }
    echo json_encode($index), '/', $row['id'], "\n";
}

function main(): void
{
    $rows = [['id'=>1,'value'=>20], ['id'=>1,'value'=>40], ['id'=>3,'value'=>60]];
    inspectRows($rows, 1);
    inspectRows($rows, 7);
    $value = std::any(5);
    $rows[1]['value'] = &$value;
    $rows[2]['id'] = '3';
    inspectRows($rows, 3);
    unset($rows[1]);
    inspectRows($rows, 1);

    $pairs = [[1, 10], [2, 20], [3, 30]];
    $index = [7 => 50];
    $saved = $index;
    foreach ($pairs as $pair) {
        $index[$pair[0]] = $pair[1];
    }
    echo json_encode($index), '/', json_encode($saved), "\n";

    $empty = [];
    $last = -1;
    foreach ($empty as $pair) {
        if ($pair[0] === 1) {
            $last = $pair[1];
            break;
        }
    }
    echo $last, '/', $pair[0], "\n";

    $data = [[1, 2], [2], [3, 4]];
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        throw new Exception($message);
    });
    $out = [];
    try {
        foreach ($data as $entry) {
            $out[$entry[0]] = $entry[1];
        }
    } catch (Exception $e) {
        echo $e->getMessage(), '/', $entry[0], '/', json_encode($out), "\n";
    }
    restore_error_handler();

    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    $named = [['id'=>1, 'value'=>null], ['id'=>2]];
    $mapped = [];
    foreach ($named as $record) {
        $mapped[$record['id']] = $record['value'];
    }
    echo json_encode($mapped), "\n";
    restore_error_handler();
}
?>
--EXPECT--
122/3 20/1 {"1":40,"3":60}/3
122/3 -1/3 {"1":40,"3":60}/3
87/3 -1/3 {"1":5,"3":60}/3
82/3 20/1 {"1":20,"3":60}/3
{"7":50,"1":10,"2":20,"3":30}/{"7":50}
-1/3
Undefined array key 1/2/{"1":2}
Undefined array key "value"
{"1":null,"2":null}
