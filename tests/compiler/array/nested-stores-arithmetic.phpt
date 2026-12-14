--TEST--
Discarded nested writes preserve COW, typed references, numeric keys and coalesced arithmetic
--FILE--
<?php
final class DimState {
    public ?int $number = null;
    public function __construct(private array $map) {}
    public function read(mixed $key): void {
        echo (int)isset($this->map[$key]), ':', (int)($this->map[$key] ?? 11), "\n";
    }
}
function writeGroups(array $input, array $keys): array {
    $i = 5;
    foreach ($keys as $key) {
        $input[$key][] = $i++;
        $input[$key]['x'] = ($input[$key]['x'] ?? 8) - 2;
    }
    return $input;
}
function countKeys(array $input, array $keys): array {
    foreach ($keys as $key) {
        $input[$key] = ($input[$key] ?? 2) + 3;
    }
    return $input;
}
function main(): void {
    $map = [1 => [7], '01' => null];
    echo json_encode(writeGroups($map, ['1', 1, '01', 'x'])), "\n";
    echo json_encode($map), "\n";
    $state = new DimState(['a' => null, 1 => '22']);
    foreach (['a', '1', 'absent'] as $key) { $state->read($key); }
    $linked = ['a' => &$state->number];
    try { writeGroups($linked, ['a']); } catch (TypeError $error) { echo "typed\n"; }
    var_dump($state->number);
    $counts = countKeys(['a'=>null, 'b'=>'3', 'c'=>0.5, 'd'=>PHP_INT_MAX], ['a', 'b', 'c', 'd', 'a', 'e']);
    var_dump($counts['a'], $counts['b'], $counts['c'], is_float($counts['d']), $counts['e']);
    try { countKeys(['a' => []], ['a']); } catch (TypeError $error) { echo "invalid\n"; }
}
?>
--EXPECT--
{"1":{"0":7,"1":5,"x":4,"2":6},"01":{"0":7,"x":6},"x":{"0":8,"x":6}}
{"1":[7],"01":null}
0:11
1:22
0:11
typed
NULL
int(8)
int(6)
float(3.5)
bool(true)
int(5)
invalid
