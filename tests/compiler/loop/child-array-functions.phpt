--TEST--
Guarded array reductions and byte lengths preserve overflow, padding and non-integer values
--FILE--
<?php
declare(strict_types=1);

class FunctionBranch {
    public ?FunctionBranch $child = null;
    public array $data = [];
    public array $rows = ['p' => ['a' => -12], 'q' => []];
}
function main(): void {
    $root = new FunctionBranch();
    $root->child = new FunctionBranch();
    $sets = [[], ['a' => -3, 'b' => 9], ['a' => 5, 7 => 2, 'b' => '4'], [0, 1, 2, 3, 4]];
    for ($i = 0; $i < count($sets); ++$i) {
        $root->child->data = $sets[$i];
        $key = ($i & 1) ? 'p' : 'q';
        $reduced = array_reduce($root->child->data ?? [], fn($c, $v) => $c + $v, 7);
        $filtered = array_sum(array_filter($root->child->data ?? [], fn($v) => $v >= 2));
        $a = strlen(implode('::', array_values($root->child->data ?? [])));
        $b = strlen(implode(',', array_pad($root->child->data ?? [], -4, "x\0")));
        $c = strlen(implode('', array_pad($root->child->data ?? [], 3, 123)));
        $size = strlen(sprintf('%d:%d', $root->rows[$key]['a'] ?? 5, $i & 1));
        $json = json_encode(['v' => $root->rows[$key]['a'] ?? 0, 'b' => $root->child->data['b'] ?? 0]);
        echo json_encode([$reduced, $filtered, $a, $b, $c, $size]), ' ', $json, "\n";
    }
    for ($i = 0; $i < 2; ++$i) {
        $text = $i ? "a" : "\xff";
        try {
            $length = strlen(json_encode(['text' => $text]));
            echo $length, ' ', json_last_error(), "\n";
        } catch (TypeError $e) {
            echo "type error ", json_last_error(), "\n";
        }
    }
    $root->child->data = [PHP_INT_MAX, 2];
    for ($i = 0; $i < 2; ++$i) {
        $sum = array_reduce($root->child->data ?? [], fn($c, $v) => $c + $v, 0);
        $large = array_sum(array_filter($root->child->data ?? [], fn($v) => $v > 1));
        echo is_float($sum) ? 'float' : 'int', ' ', is_float($large) ? 'float' : 'int', "\n";
    }
}
?>
--EXPECT--
[7,0,0,11,9,3] {"v":0,"b":0}
[13,9,5,10,6,5] {"v":-12,"b":9}
[18,11,7,8,3,3] {"v":0,"b":"4"}
[17,9,13,9,5,5] {"v":-12,"b":0}
type error 5
12 0
float float
float float
