--TEST--
Array and string consumers preserve nulls, binary strings, fallback conversions and merge order
--FILE--
<?php
declare(strict_types=1);
function main(): void
{
    $a = ['a'=>null, 'b'=>2, 7=>3, '07'=>5];
    $b = [7=>20, 'a'=>9, '07'=>4];
    $c = [9=>5, 'a'=>0];
    $needles = ['ab', '2', ''];
    $data = "a\xff\0";
    $sum = 0;
    for ($i = 0; $i < 3; $i++) {
        $key = $i === 0 ? 'a' : ($i === 1 ? 'b' : 'c');
        $v = isset($a[$key]) ? $a[$key] : 9;
        $w = array_key_exists($key, $a) ? $a[$key] : 9;
        $sum += count(array_intersect(array_keys($a), array_keys($b)));
        $sum += str_contains('x' . $needles[$i] . $i, $needles[$i]) ? 10 : 0;
        $sum += strlen(str_replace($needles[$i], '-', 'x' . $needles[$i] . $i));
        $sum += $data[$i] === "\xff" ? 100 : 0;
        $sum += "\0" === $data[$i - 3] ? 1000 : 0;
        $text = '[' . (($i & 1) ? 'v' . ($i & 3) : 'z') . ']';
        $out = array_merge($a, $b, $c);
        echo json_encode([$v, $w]), $text, ' ', $sum, "\n";
    }
    echo json_encode($out), "\n";
    $bad = [3];
    for ($i = 0; $i < 1; ++$i) {
        try {
            var_dump(str_contains('a' . $bad[$i], $bad[$i]));
        } catch (TypeError $e) {
            echo "strict\n";
        }
    }
}
?>
--EXPECT--
[9,null][z] 16
[2,2][v1] 132
[9,9][z] 1147
{"a":0,"b":2,"0":3,"07":4,"1":20,"2":5}
strict
