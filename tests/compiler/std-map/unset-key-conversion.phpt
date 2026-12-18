--TEST--
Std container unset requires exact key types and preserves data on failure
--FILE--
<?php
function removeKeys(mixed $integer, mixed $string): void {
    $map = std::map<string, int>();
    $map["123"] = 1;
    try { unset($map[$integer]); } catch (TypeError $e) { echo "map\n"; }
    var_dump(count($map));
    unset($map[$string]);
    var_dump(count($map));

    $vector = std::vector<int>([42]);
    try { unset($vector[$string]); } catch (TypeError $e) { echo "vector\n"; }
    var_dump($vector[0]);
    unset($vector[$integer]);
    var_dump($vector[0]);
}
function main(): void { removeKeys(0, '123'); }
?>
--EXPECT--
map
int(1)
int(0)
vector
int(42)
int(0)
