--TEST--
Array replacement preserves keys, references, operand snapshots and fallback errors
--FILE--
<?php
class ReplaceFields {
    public array $data = ['old'];
    public function __get(string $key): array {
        $this->data = ['new'];
        return [4 => 'tail'];
    }
}
function replacePair(mixed $left, mixed $right): array {
    return array_replace($left, $right);
}
function snapshotPair(mixed $fields): void {
    echo json_encode(array_replace($fields->data, $fields->extra)), "\n";
}
function main(): void {
    $left = [9 => 'x', -1 => 'y', 'a' => [1]];
    $right = [9 => 'z', '01' => 5];
    $result = array_replace($left, $right);
    $result['a'][0] = 2;
    $result[] = 3;
    echo json_encode($result), "\n", json_encode($left), "\n";
    $b = [4];
    $original = std::any(3);
    $b[0] =& $original;
    $replaced = replacePair([], $b);
    $original = 7;
    echo $replaced[0], "\n";
    snapshotPair(new ReplaceFields());
    echo json_encode(array_replace([1], [2], [3])), "\n";
    try { replacePair([1], false); } catch (TypeError $e) { echo "invalid\n"; }
}
?>
--EXPECT--
{"9":"z","-1":"y","a":[2],"01":5,"10":3}
{"9":"x","-1":"y","a":[1]}
7
{"0":"old","4":"tail"}
[3]
invalid
