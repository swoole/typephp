--TEST--
Universal array search uses the same membership test as array_search
--FILE--
<?php
function hasValue(array $values, mixed $needle): void
{
    var_dump($values->search($needle, true) !== false, false === $values->search($needle));
}

function main(): void
{
    hasValue(['zero'], 'zero');
    hasValue(['' => '01'], 1);
    hasValue(['one'], 'missing');
}
?>
--EXPECT--
bool(true)
bool(false)
bool(false)
bool(false)
bool(false)
bool(true)
