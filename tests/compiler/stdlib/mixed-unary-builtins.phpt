--TEST--
Mixed builtin arguments preserve object identity, numeric widening, binary strings and type errors
--FILE--
<?php
declare(strict_types=1);

class InputBase {}
final class InputChild extends InputBase {}

final class InputFields {
    public function __get(string $name): mixed {
        echo "get ", $name, "\n";
        if ($name === 'title') { return 'Hello'; }
        return ['items' => 3];
    }
}

function checkFields(mixed $source): void {
    echo lcfirst($source->title), "\n";
    var_dump(array_is_list($source->data));
    echo json_encode(array_values($source->data)), "\n";
}

function checkInvalid(mixed $v): void {
    try { get_class($v); } catch (TypeError $e) { echo "class "; }
    try { array_is_list($v); } catch (TypeError $e) { echo "list "; }
    try { array_values($v); } catch (TypeError $e) { echo "values "; }
    try { ucfirst($v); } catch (TypeError $e) { echo "first "; }
    try { str_ends_with($v, ''); } catch (TypeError $e) { echo "ends "; }
    try { abs($v); } catch (TypeError $e) { echo "abs\n"; }
}

function main(): void {
    foreach ([new InputChild(), new InputBase()] as $object) {
        echo get_class($object), "\n";
    }
    foreach (["a\0Z", "B", ""] as $text) {
        echo bin2hex(ucfirst($text)), '/', bin2hex(lcfirst($text)), ' ',
            (int) str_ends_with($text, "\0Z"), (int) str_ends_with($text, ''), "\n";
    }
    foreach ([-4, -1.5, PHP_INT_MIN] as $number) {
        $result = abs($number);
        echo gettype($result), ' ', (int) ($result > 0), "\n";
    }
    foreach ([[1, 2], [1 => 3, 0 => 4], []] as $items) {
        $values = array_values($items);
        $values[] = 5;
        echo (int) array_is_list($items), ' ', count($items), ' ', json_encode($values), "\n";
    }
    checkFields(new InputFields());
    checkInvalid(null);
}
?>
--EXPECT--
InputChild
InputBase
41005a/61005a 11
42/62 01
/ 01
integer 1
double 1
double 1
1 2 [1,2,5]
0 2 [3,4,5]
1 0 [5]
get title
hello
get data
bool(false)
get data
[3]
class list values first ends abs
