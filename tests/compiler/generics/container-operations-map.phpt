--TEST--
Map operations preserve fixed-width key and value types, order and independent vector storage
--FILE--
<?php
function requireKeys(std::vector<uint8> $keys): int {
    return $keys->first();
}
function requireValues(std::vector<float32> $values): float {
    return $values->last();
}
function changeKey(string &$key): string {
    $key = "changed";
    return "value";
}
function main(): void {
    $map = std::map<uint8, float32>();
    var_dump($map->keys()->isEmpty(), $map->values()->count());
    var_dump($map->insert(257, 1.5), $map->insert(1, 2.5), $map[1]);
    var_dump(requireKeys($map->keys()), requireValues($map->values()));
    $keys = $map->keys();
    $values = $map->values();
    $alias = $map->toStdMap<uint8, float32>();
    foreach ($map as $key => $value) {
        try { $alias->insert(2, 0); } catch (Error $e) { echo "insert\n"; }
        try { $alias->remove(1); } catch (Error $e) { echo "remove\n"; }
        break;
    }
    var_dump($map->remove(257), $map->remove(1), $map->isEmpty());
    var_dump($keys[0], $values[0]);
    $tree = std::orderedMap<string, string>();
    $name = 'bob';
    var_dump($tree->insert($name, changeKey($name)), $tree->insert('alice', 'first'));
    var_dump($tree->insert('bob', 'other'), $tree['bob'], $name);
    $names = $tree->keys();
    $saved = $tree->values();
    $tree['bob'] = 'new';
    var_dump($names->first(), $names->last(), $saved->first(), $saved->last());
    var_dump($tree->remove('bob'), $tree->remove('bob'), $tree->count());
    try { $tree->insert('x', std::any(1)); } catch (TypeError $e) { echo "type\n"; }
    var_dump($tree->count());
}
?>
--EXPECT--
bool(true)
int(0)
bool(true)
bool(false)
float(1.5)
int(1)
float(1.5)
insert
remove
bool(true)
bool(false)
bool(true)
int(1)
float(1.5)
bool(true)
bool(true)
bool(false)
string(5) "value"
string(7) "changed"
string(5) "alice"
string(3) "bob"
string(5) "first"
string(5) "value"
bool(true)
bool(false)
int(1)
type
int(1)
