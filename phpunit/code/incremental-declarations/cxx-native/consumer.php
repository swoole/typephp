<?php

function main(): void
{
    $counter = new NativeCounter();
    $copy = clone $counter;
    var_dump($counter->add(3), $copy->value);
    $label = new NativeLabel();
    var_dump($label->name, $label->length());
    $reader = new NativeReader(38);
    $readers = std::map<string, NativeReader>();
    $readers['user'] = $reader;
    var_dump($readers['user']->read());
    try {
        $bad = new NativeReader(-1);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    } finally {
        echo "finally\n";
    }
    try {
        $empty = new NativeReader(0);
        $empty->read();
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
}
