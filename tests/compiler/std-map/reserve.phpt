--TEST--
Map and vector reserve capacity without changing values, bindings or count
--FILE--
<?php
#[Native]
class NativeStore {
    public static std::map<int, int> $items;
    public std::vector<int> $values;
}
class Store {
    public std::map<string, int> $items;
}
function capacity(): int {
    echo "once\n";
    return 64;
}
function resizeMap(std::map<string, int> $map, mixed $n): void {
    $map->reserve($n);
}
function passMap(std::map<string, int> $map): std::map<string, int> {
    return $map;
}
function main(): void {
    $v = std::vector<int>([7, 9]);
    $v->reserve(capacity());
    $v->reserve(0);
    $v[] = 11;
    var_dump(count($v), $v[0], $v[2]);
    $m = std::map<string, int>(['hello' => 123]);
    passMap($m)->reserve(128);
    $m->reserve(1);
    resizeMap($m, 256);
    try { $v->reserve(-1); } catch (ValueError $e) { echo "negative\n"; }
    try { resizeMap($m, '32'); } catch (TypeError $e) { echo "type\n"; }
    foreach ($m as $k => $value) {
        try { resizeMap($m, 512); } catch (Error $e) { echo "guard\n"; }
    }
    var_dump(count($m), $m['hello']);
    NativeStore::$items->reserve(128);
    NativeStore::$items[90] = 1;
    $native = new NativeStore();
    $native->values->reserve(64);
    $native->values[] = 2;
    $store = new Store();
    $store->items->reserve(32);
    $store->items['key'] = 3;
    var_dump(NativeStore::$items[90], $native->values[0], $store->items['key']);
}
?>
--EXPECT--
once
int(3)
int(7)
int(11)
negative
type
guard
int(1)
int(123)
int(1)
int(2)
int(3)
