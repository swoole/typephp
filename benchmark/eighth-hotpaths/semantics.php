<?php

// This fixture is copied next to the workload by prepare-semantics.py.
function eighthFilled(int $start, int $count, mixed $value): array { return array_fill($start, $count, $value); }
function eighthSemanticProbe(): array {
    $arrays = [];
    $left = eighthEmpty();
    $right = $left;
    $left[] = 7;
    $right['key'] = 9;
    $arrays[] = [$left, $right, eighthEmpty()];
    $alias =& $left;
    $alias[] = 11;
    sort($left);
    array_unshift($right, 3);
    $arrays[] = [$left, $right];
    for ($i = -3; $i < 4; ++$i) { $arrays[] = [eighthLocalPacked($i), eighthEmptyWrite($i)]; }
    foreach ([0, -3, 4] as $start) {
        foreach ([0, 1, 3] as $count) { $arrays[] = eighthFilled($start, $count, ['x' => 1]); }
    }
    $rows = eighthFilled(0, 2, ['x' => 1]);
    $rows[0]['x'] = 7;
    $arrays[] = $rows;
    $object = new stdClass();
    $object->value = 1;
    $objects = eighthFilled(0, 2, $object);
    $objects[0]->value = 9;
    $arrays[] = [$objects[0]->value, $objects[1]->value];
    $errors = [];
    try { eighthFilled(0, -1, 0); } catch (Throwable $error) { $errors[] = [get_class($error), $error->getMessage()]; }
    try { eighthFilled(0, PHP_INT_MAX, 0); } catch (Throwable $error) { $errors[] = [get_class($error), $error->getMessage()]; }
    try { eighthFilled(PHP_INT_MAX, 2, 0); } catch (Throwable $error) { $errors[] = [get_class($error), $error->getMessage()]; }
    foreach ([null, true, false, 1, 1.5, 'interned', str_repeat('x', 16), []] as $payload) {
        $arrays[] = eighthFilled(0, 2, $payload);
    }
    $arrays[] = eighthFilled(0, 2, eighthEmpty());
    $seed = str_repeat('v', 16);
    $reference =& $seed;
    $filled = eighthFilled(0, 2, $reference);
    $reference = 'changed';
    $arrays[] = $filled;
    $strings = [];
    foreach (['', '0', "\x00ab\x80\xff", '0123456789abcdef'] as $value) {
        foreach ([PHP_INT_MIN, -128, -9, -1, 0, 1, 9, 128, PHP_INT_MAX] as $offset) {
            $strings[] = bin2hex(eighthTail($value, $offset));
            foreach ([PHP_INT_MIN, -9, -1, 0, 1, 3, 16, PHP_INT_MAX] as $length) {
                $strings[] = bin2hex(eighthSlice($value, $offset, $length));
            }
        }
    }
    $allBytes = '';
    for ($i = 0; $i < 256; ++$i) { $allBytes .= chr($i); }
    $strings[] = eighthHex($allBytes);
    $strings[] = eighthHex('');
    $copy = eighthSlice('abcdef', 0, 6);
    $changed = $copy;
    $changed[0] = 'Z';
    $strings[] = [$copy, $changed];
    return [$arrays, $errors, $strings];
}
