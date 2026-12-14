--TEST--
Mixed field consumers read properties once and preserve Countable and invalid arguments
--FILE--
<?php
declare(strict_types=1);

final class FieldCount implements Countable {
    public function count(): int { echo "count "; return 8; }
}

final class MagicFields {
    public function __get(string $name): mixed {
        echo $name, ' ';
        if ($name === 'items') { return new FieldCount(); }
        return '01';
    }
}

function probeFields(array $values, array $map): void {
    $text = '';
    foreach ($values as $value) {
        echo (int)is_string($value->key), ' ', (int)isset($map[$value->key]), ' ', (int)($map[$value->key] ?? -1), "\n";
        $text .= $value->key;
        try { echo count($value->items), "\n"; } catch (TypeError $e) { echo "invalid\n"; }
    }
    echo $text, "\n";
}

function main(): void {
    probeFields([(object)['key'=>1, 'items'=>[3, 4]], new MagicFields(), (object)['key'=>'absent', 'items'=>null]],
        [1=>null, '01'=>5]);
    foreach ([['items'=>[1]], ['items'=>new FieldCount()], ['items'=>false]] as $row) {
        try { echo count($row['items']), "\n"; } catch (TypeError $e) { echo "invalid\n"; }
    }
}
?>
--EXPECT--
0 0 -1
2
key 1 key 1 key 5
key items count 8
1 0 -1
invalid
101absent
1
count 8
invalid
