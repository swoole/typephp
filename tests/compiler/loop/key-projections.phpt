--TEST--
Foreach projection keeps normalized keys, last binding, references and fallback values
--FILE--
<?php
declare(strict_types=1);
function main(): void
{
    $source = [1 => 5, '01' => false, 'x' => null, 'z' => "a\0b"];
    $keys = [1, '01', '1', 'x', 'z', 'missing'];
    $count = 0;
    for ($i = 0; $i < 3; $i++) {
        $dest = [];
        foreach ($keys as $key) {
            $dest[$key] = $source[$key] ?? 7;
        }
        $set = [];
        foreach ($keys as $value) {
            $set[$value] = true;
        }
        $count += count($set);
        echo json_encode([$dest, $set, $key, $value, $count]), "\n";
        if ($i === 0) {
            $keys = [1, '01', '1', 'extra', 'ref'];
            $external = std::any(42);
            $source['ref'] = &$external;
            $source['extra'] = [123];
        } else {
            $keys = [];
        }
    }
    $rows = [['id'=>1], ['id'=>'1'], ['id'=>'01'], ['id'=>-1], ['id'=>1]];
    $groups = [];
    foreach ($rows as $row) {
        $id = $row['id'];
        $groups[$id] = ($groups[$id] ?? 0) + 1;
    }
    echo json_encode($groups), "\n";

    $live = [2, 4, 6];
    $saved = $live;
    foreach ($live as $index => &$ref) {
        if ($index === 0) {
            unset($live[1]);
            $live[] = 8;
        }
        $ref += $index;
    }
    $ref = 99;
    unset($ref);
    echo json_encode([$live, $saved, $index]), "\n";
}
?>
--EXPECT--
[{"1":5,"01":false,"x":7,"z":"a\u0000b","missing":7},{"1":true,"01":true,"x":true,"z":true,"missing":true},"missing","missing",5]
[{"1":5,"01":false,"extra":[123],"ref":42},{"1":true,"01":true,"extra":true,"ref":true},"ref","ref",9]
[[],[],"ref","ref",9]
{"1":3,"01":1,"-1":1}
[{"0":2,"2":8,"3":99},[2,4,6],3]
