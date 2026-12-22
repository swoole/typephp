<?php
#[Native]
class NativeOption {}
class ZendOption {}

function chooseObject(bool $pickZend): void {
    $z = new ZendOption();
    $n = new NativeOption();
    $result = $pickZend ? $z : $n;
    echo get_class($result);
}
