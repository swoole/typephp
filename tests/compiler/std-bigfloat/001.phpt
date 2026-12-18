--TEST--
std bigfloat: vector push_back and read
--FILE--
<?php

function main() {
    ini_set('precision', 17);
    $v = std::vector<bigfloat>();
    $v[] = std::bigFloat(3.14);
    $v[] = std::bigFloat(2.71);
    $v[] = std::bigFloat(100);

    var_dump($v[0]->toString());
    var_dump($v[1]->toString());
    var_dump($v[2]->toString());
    var_dump(count($v));
}
?>
--EXPECT--
string(18) "3.1400000000000001"
string(4) "2.71"
string(3) "100"
int(3)
