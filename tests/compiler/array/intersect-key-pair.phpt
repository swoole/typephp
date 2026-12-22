--TEST--
Two-array key intersection preserves keys, references and ordered reads
--FILE--
<?php
class IntersectFields {
    public array $data = ['old'];
    public function __get(string $name): array {
        $this->data = ['new'];
        return [null];
    }
}
function intersectPair(mixed $a, mixed $b): array {
    return array_intersect_key($a, $b);
}
function snapshotFields(mixed $obj): void {
    echo json_encode(array_intersect_key($obj->data, $obj->other)), "\n";
}
function main(): void {
    $a = [9 => 1, '01' => [2], -1 => null, 'absent' => 5];
    $b = [-1 => true, '01' => null, 9 => false];
    $result = intersectPair($a, $b);
    $result['01'][0] = 7;
    echo json_encode($result), "\n", json_encode($a), "\n";
    $n = std::any(1);
    $values = [0, 1, 2];
    $values[1] =& $n;
    $shared = intersectPair($values, [null, null]);
    $n = 5;
    echo json_encode($shared), "\n";
    echo json_encode(array_intersect_key($a, $b, [9 => 0])), "\n";
    snapshotFields(new IntersectFields());
    try { intersectPair([], false); } catch (TypeError $e) { echo "invalid\n"; }
}
?>
--EXPECT--
{"9":1,"01":[7],"-1":null}
{"9":1,"01":[2],"-1":null,"absent":5}
[0,5]
{"9":1}
["old"]
invalid
