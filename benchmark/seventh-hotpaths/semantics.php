<?php
function seventhBits(float $value): string {
    return is_nan($value) ? 'NAN' : bin2hex(pack('d', $value));
}
function seventhProbe(): array {
    $state = new SeventhState(1.25);
    $properties = [seventhFlag($state), seventhRatio($state), seventhCount($state)];
    $flag =& $state->ready;
    $flag = false;
    $ratio =& $state->ratio;
    $ratio = -2.5;
    $rows =& $state->rows;
    $rows[] = 5;
    $properties[] = seventhFlag($state);
    $properties[] = seventhRatio($state);
    $properties[] = seventhCount($state);
    unset($state->ready, $state->ratio, $state->rows);
    try { $properties[] = seventhFlag($state); } catch (Error $error) { $properties[] = $error->getMessage(); }
    try { $properties[] = seventhRatio($state); } catch (Error $error) { $properties[] = $error->getMessage(); }
    try { $properties[] = seventhCount($state); } catch (Error $error) { $properties[] = $error->getMessage(); }
    eval('function seventhZendUnset($object): void { unset($object->ready, $object->ratio, $object->rows); }');
    seventhZendUnset($state);
    try { $properties[] = seventhFlag($state); } catch (Error $error) { $properties[] = $error->getMessage(); }
    try { $properties[] = seventhRatio($state); } catch (Error $error) { $properties[] = $error->getMessage(); }
    try { $properties[] = seventhCount($state); } catch (Error $error) { $properties[] = $error->getMessage(); }
    $numeric = [];
    foreach ([-INF, -1.5, -0.0, 0.0, 1.5, INF, NAN] as $left) {
        foreach ([-INF, -1.5, -0.0, 0.0, 1.5, INF, NAN] as $right) {
            $numeric[] = [seventhBits(seventhMinFloat($left, $right)), seventhBits(seventhMaxFloat($left, $right))];
        }
    }
    $integers = [];
    foreach ([PHP_INT_MIN, -1, 0, 1, PHP_INT_MAX] as $left) {
        foreach ([PHP_INT_MIN, -1, 0, 1, PHP_INT_MAX] as $right) {
            $integers[] = [seventhMinInteger($left, $right), seventhMaxInteger($left, $right)];
        }
    }
    return [$properties, $numeric, $integers];
}
