--TEST--
Rebinding walked reference slots separates arrays and keeps old references intact
--FILE--
<?php
function main(): void {
    $a = ['k' => 1, 3 => 2];
    $old = std::any(7);
    $next = std::any(8);
    $a['k'] =& $old;
    array_walk($a, function (&$v, $key) { $v *= 2; });
    $b = $a;
    $b['k'] =& $next;
    $b['3'] =& $next;
    $next = 10;
    echo json_encode($a), '|', json_encode($b), '|', $old, "\n";
    $values = [PHP_INT_MAX, '2', 1.5];
    array_walk($values, function (&$v, $key) { $v += 1; });
    var_dump(is_float($values[0]), $values[1], $values[2]);
}
?>
--EXPECT--
{"k":14,"3":4}|{"k":10,"3":10}|14
bool(true)
int(3)
float(2.5)
