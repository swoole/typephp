<?php
function main()
{
    $str = std::writeBuffer();
    $str->writeBytes("hello world");
    $str->seek(2);
    $str->writeByte(ord('$'));
    var_dump($str->toString());
}
