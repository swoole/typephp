--TEST--
std bigint: foreach
--FILE--
<?php

function main() {
    $v = std::vector<bigint>();
    $v[] = std::bigInt(10);
    $v[] = std::bigInt(20);
    $v[] = std::bigInt(30);

    $sum = 0;
    foreach ($v as $k => $val) {
        $sum = $sum + $val->toInt();
    }
    var_dump($sum);
}
?>
--EXPECT--
int(60)
