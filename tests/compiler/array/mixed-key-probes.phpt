--TEST--
Mixed array keys preserve null buckets, numeric strings, references and fallback behavior
--FILE--
<?php
function queryKeys(array $map, array $keys): void {
    foreach ($keys as $key) {
        echo (int)array_key_exists($key, $map), (int)isset($map[$key]), (int)empty($map[$key]), ':';
        echo (int)($map[$key] ?? -1), ',', $map[$key] ?? 'missing', "\n";
    }
}
function probeValue(): mixed { return 17; }
function main(): void {
    $value = probeValue();
    $map = [1 => null, '01' => 0, 'a' => 9, -3 => &$value, "s\0a" => 31];
    queryKeys($map, ['1', 1, '01', 'a', '-3', -3, "s\0a", 'absent', false, true]);
    $value = 8;
    queryKeys($map, ['-3']);
    foreach ([[], new stdClass(), 'a'] as $key) {
        try {
            var_dump(array_key_exists($key, $map));
        } catch (TypeError $error) {
            echo "invalid\n";
        }
    }
}
?>
--EXPECT--
101:-1,missing
101:-1,missing
111:0,0
110:9,9
110:17,17
110:17,17
110:31,31
001:-1,missing
001:-1,missing
101:-1,missing
110:8,8
invalid
invalid
bool(true)
