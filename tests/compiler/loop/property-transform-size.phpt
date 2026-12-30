--TEST--
Property array transformations preserve sizes, COW, mixed keys and integer conversion
--FILE--
<?php
class SizeSource {
    public array $values = ['a' => 1, 'b' => 2, 'c' => 3];
    public array $rows = ['a' => [1, 2], 'b' => [3, 4]];
}
function main(): void {
    $o = new SizeSource();
    $sum = 0;
    for ($i = 0; $i < 5; $i++) {
        $copy = $o->values;
        $o->values['a'] = ($o->values['b'] ?? 0) + ($o->rows['a'][0] ?? 0);
        $sum += count(array_reverse($o->values ?? [], true));
        $sum += count(array_replace($o->values ?? [], ['a' => 7, 'x' => 3]));
        $sum += count(array_replace_recursive($o->values ?? [], ['c' => 10]));
        $sum += count(array_diff_assoc($o->values ?? [], ['b' => $i & 3]));
        $sum += count(array_intersect_assoc($o->values ?? [], ['a' => 3, 'c' => 3]));
        $sum += count(array_chunk($o->values ?? [], 2, true));
        $sum += count(array_slice($o->values ?? [], 1, null, true));
        $sum += count(array_pad($o->values ?? [], 4, 0));
        $sum += count(array_filter($o->values ?? [], 'strlen'));
        $sum += count(array_merge($o->rows['a'] ?? [], $o->rows['b'] ?? []));
        $sum += array_sum(array_values($o->rows['b'] ?? []));
        $sum += strlen(implode('::', array_keys($o->values ?? [])));
        echo json_encode([$sum, $copy, $o->values]), "\n";
        if ($i === 0) {
            $o->values['b'] = '2';
            $o->values['c'] = '';
            $o->values[7] = 0;
        } elseif ($i === 1) {
            unset($o->values['b']);
            $o->rows['b'] = ['2', 6];
        } elseif ($i === 2) {
            $o->values = [];
        }
    }
}
?>
--EXPECT--
[44,{"a":1,"b":2,"c":3},{"a":3,"b":2,"c":3}]
[95,{"a":3,"b":"2","c":"","7":0},{"a":3,"b":"2","c":"","7":0}]
[137,{"a":3,"c":"","7":0},{"a":1,"c":"","7":0}]
[162,[],{"a":1}]
[187,{"a":1},{"a":1}]
