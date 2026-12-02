--TEST--
Array append rejects occupied maximum indices for native scalar values
--FILE--
<?php
function main(): void
{
    $ints = [PHP_INT_MAX => 17];
    try { $ints[] = 23; }
    catch (Error $error) { echo 'int: ', $error->getMessage(), "\n"; }
    var_dump($ints[PHP_INT_MAX], count($ints));

    $floats = [PHP_INT_MAX => 17];
    try { $floats[] = 2.5; }
    catch (Error $error) { echo 'float: ', $error->getMessage(), "\n"; }
    var_dump($floats[PHP_INT_MAX], count($floats));

    $bools = [PHP_INT_MAX => 17];
    try { $bools[] = true; }
    catch (Error $error) { echo 'bool: ', $error->getMessage(), "\n"; }
    var_dump($bools[PHP_INT_MAX], count($bools));

    $nulls = [PHP_INT_MAX => 17];
    try { $nulls[] = null; }
    catch (Error $error) { echo 'null: ', $error->getMessage(), "\n"; }
    var_dump($nulls[PHP_INT_MAX], count($nulls));

    unset($ints[PHP_INT_MAX]);
    $ints[] = 29;
    var_dump($ints[PHP_INT_MAX]);
    try { $ints[] = 31; }
    catch (Error $error) { echo 'reuse: ', $error->getMessage(), "\n"; }
    var_dump($ints[PHP_INT_MAX], count($ints));
}
?>
--EXPECT--
int: Cannot add element to the array as the next element is already occupied
int(17)
int(1)
float: Cannot add element to the array as the next element is already occupied
int(17)
int(1)
bool: Cannot add element to the array as the next element is already occupied
int(17)
int(1)
null: Cannot add element to the array as the next element is already occupied
int(17)
int(1)
int(29)
reuse: Cannot add element to the array as the next element is already occupied
int(29)
int(1)
