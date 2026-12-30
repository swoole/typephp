--TEST--
Join consumers preserve byte offsets, mixed values, extremes and JSON errors
--FILE--
<?php
declare(strict_types=1);
class JoinInput {
    public array $values = [];
}
function main(): void {
    $o = new JoinInput();
    $inputs = [[], [112, 23, -123], ['a' => "a\0b", 2, 4, "ab"], [0, false, null, 3.5], [PHP_INT_MIN, PHP_INT_MAX], ["\xff"]];
    for ($i = 0; $i < count($inputs); ++$i) {
        $o->values = $inputs[$i];
        $a = strpos(implode('::', $o->values ?? []), '2');
        $b = strpos(implode(':', $o->values ?? []), ':');
        $c = strlen(substr(implode("a\0", $o->values ?? []), 2, 5));
        $d = strlen(implode('-', array_slice($o->values ?? [], 1, 2)));
        $e = strlen(substr(str_pad((string)($o->values[0] ?? 0), 6, '.', STR_PAD_LEFT), 1));
        try {
            $f = strlen(json_encode(array_values($o->values ?? [])));
            echo json_encode([$a, $b, $c, $d, $e, $f, json_last_error()]), "\n";
        } catch (TypeError $e1) {
            echo 'json error ', json_last_error(), "\n";
        }
    }
}
?>
--EXPECT--
[false,false,0,0,5,2,0]
[2,3,5,7,5,13,0]
[5,3,5,3,5,21,0]
[false,1,5,1,5,18,0]
[2,20,5,19,19,42,0]
json error 5
