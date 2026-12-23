<?php
function main()
{
    $str = std::buffer("hello world");
    $str[2] = "$";
    var_dump($str->toString());
}
