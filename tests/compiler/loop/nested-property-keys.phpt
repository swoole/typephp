--TEST--
Nested property writes separate shared arrays, normalize numeric keys and update references
--FILE--
<?php
class GroupRows {
    public array $rows = [2 => ['a' => 5, 0 => 6], '02' => ['a' => 9]];
}

function main(): void {
    $o = new GroupRows();
    $before = $o->rows;
    $group = '2';
    $key = '0';
    for ($i = 0; $i < 3; $i++) {
        $o->rows[$group]['a'] = $i + 1;
        $o->rows[$group][$key] = $i + 7;
        $o->rows[$group][1] = $i & 1;
        if ($i === 1) {
            $group = '02';
        }
    }
    echo json_encode([$before, $o->rows]), "\n";
    $ref =& $o->rows[2]['a'];
    $group = '2';
    for ($i = 0; $i < 2; $i++) {
        $o->rows[$group]['a'] = $i + 10;
    }
    echo $ref, "\n";
}
?>
--EXPECT--
[{"2":{"a":5,"0":6},"02":{"a":9}},{"2":{"a":2,"0":8,"1":1},"02":{"a":3,"0":9,"1":0}}]
11
