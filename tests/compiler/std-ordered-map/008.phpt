--TEST--
std orderedMap: same type assignment shares the container
--FILE--
<?php
function main() {
    $a = std::orderedMap<int, int>();
    $b = std::orderedMap<int, int>();

    $b[10] = 100;
    $b[20] = 200;
    $a = $b;

    var_dump(count($a));
    var_dump($a[10]);
    var_dump($a[20]);

    $a[10] = 999;
    var_dump($b[10]);
}
?>
--EXPECT--
int(2)
int(100)
int(200)
int(999)
