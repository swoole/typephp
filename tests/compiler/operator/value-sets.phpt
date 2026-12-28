--TEST--
Value sets preserve decimal keys, collisions, references and effects after an early match
--FILE--
<?php
declare(strict_types=1);

class SetOffsets implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "has $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "read $key\n"; return ['ok', 'ok']; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

class SetLabel
{
    public function __toString(): string { echo "convert\n"; return 'ok'; }
}

function checkSets(array $rows): void
{
    $freq = 'array_count_values';
    $flip = 'array_flip';
    $fill = 'array_fill_keys';
    foreach ($rows as $r) {
        $a = array_count_values($r['items']);
        $b = array_flip($r['items']);
        $c = array_fill_keys($r['items'], "v\0x");
        $values = $r['items'];
        if ($a !== $freq($values) || $b !== $flip($values) || $c !== $fill($values, "v\0x")) {
            echo "wrong table\n";
        }
        echo count(array_count_values($r['items'])), ' ', count(array_flip($r['items'])), ' ',
            count(array_fill_keys($r['items'], null)), "\n";
        echo json_encode([
            array_count_values($r['items'])[2] ?? -1,
            array_flip($r['items'])[2] ?? 'absent',
            array_flip($r['items'])['02'] ?? 'absent',
            isset(array_fill_keys($r['items'], false)[2]),
            isset(array_fill_keys($r['items'], null)[2]),
            array_fill_keys($r['items'], 'matched')['02'] ?? 'absent',
        ]), "\n";
    }
}

function setReference(mixed $v): void
{
    $values = ['a' => &$v, 4 => '02', 'last' => '2', 6 => 'unused', 'zero' => 0];
    unset($values[6]);
    checkSets([['items' => $values]]);
    foreach ([['items' => $values]] as $r) {
        $counts = array_count_values($r['items']);
        $reversed = array_flip($r['items']);
        $v = 'later';
        echo json_encode([$counts, $reversed]), "\n";
    }
}

function main(): void
{
    setReference(2);
    checkSets([
        ['items' => [2, '2', '02', '-0', 0, -2, '-2', 'a', 'a', "x\0a", "x\0b"]],
        ['items' => [2, 34, 2, 66, '34', '02']],
        ['items' => ['a', 'A', 'a', '2', '02', '-1', -1]],
        ['items' => range(0, 50)],
        ['items' => []],
    ]);
    foreach ([[], ['items' => null], new SetOffsets(), ['items' => false]] as $r) {
        try {
            echo array_count_values($r['items'] ?? [])['ok'] ?? 'empty', "\n";
        } catch (TypeError $e) { echo "bad source\n"; }
    }
    set_error_handler(function (int $level, string $msg, string $file, int $line): bool {
        if ($level !== E_WARNING || $file === '' || $line <= 0) {
            return false;
        }
        if (str_contains($msg, 'array_count_values')) {
            echo "count warning\n";
        } elseif (str_contains($msg, 'array_flip')) {
            echo "flip warning\n";
        } elseif (str_contains($msg, 'Undefined array key')) {
            echo "key warning\n";
        } else {
            return false;
        }
        return true;
    });
    foreach ([['items' => ['ok', false, 'ok', []]]] as $r) {
        echo array_count_values($r['items'])['ok'] ?? -1, "\n";
        echo (int) isset(array_flip($r['items'])['ok']), "\n";
        echo count(array_count_values($r['items'])), "\n";
        echo json_encode(array_count_values($r['items'])), "\n";
    }
    foreach ([[]] as $r) {
        try {
            echo (int) isset(array_flip($r['items'])['ok']);
        } catch (TypeError $e) { echo "missing source\n"; }
    }
    restore_error_handler();
    foreach ([['items' => ['ok', new SetLabel()]]] as $r) {
        echo array_fill_keys($r['items'], 5)['ok'] ?? 0, "\n";
        echo count(array_fill_keys($r['items'], true)), "\n";
        echo json_encode(array_fill_keys($r['items'], 'ok')), "\n";
    }
}
?>
--EXPECT--
3 3 3
[2,"last",4,true,false,"matched"]
[{"2":2,"02":1,"0":1},{"2":"last","02":4,"0":"zero"}]
8 8 8
[2,1,2,true,false,"matched"]
4 4 4
[2,2,5,true,false,"matched"]
5 5 5
[1,3,4,true,false,"matched"]
51 51 51
[1,2,"absent",true,false,"absent"]
0 0 0
[-1,"absent","absent",false,false,"absent"]
empty
empty
has items
read items
2
bad source
count warning
count warning
2
flip warning
flip warning
1
count warning
count warning
1
count warning
count warning
{"ok":2}
key warning
missing source
convert
5
convert
1
convert
{"ok":"ok"}
