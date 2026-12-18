<?php

function main()
{
    $array = std::array<int, [19, 16, 13]>();
    $index = 9;
    $index2 = 5;
    $array[$index2][$index][0] = 2026;

    var_dump($array[$index2][$index][0]);
    var_dump($array[$index2][$index]);
}
