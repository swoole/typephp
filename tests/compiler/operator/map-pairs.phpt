--TEST--
Two-array maps pair values by iteration order and replay failed projections
--FILE--
<?php
declare(strict_types=1);

class PairLabel
{
    public function __toString(): string
    {
        echo "converted\n";
        return 'tail';
    }
}

function pairs(array $first, array $second): void
{
    $out = array_map(fn($a, $b) => [$a, $b], $first, $second);
    echo json_encode($out), "\n";
}

function capturedPairs(array $first, array $second, int $b, int $peer, string $other): void
{
    $sum = array_map(fn($a, $b) => $a + $b + $peer, $first, $second);
    $name = array_map(fn($a, $b) => $b . $other . $a, $first, $second);
    echo json_encode([$sum, $name, $b]), "\n";
}

function pairRefs(mixed $value): void
{
    $left = [1, 2];
    $right = [3, &$value];
    $out = array_map(fn($a, $b) => ['first' => $a, 'second' => $b], $left, $right);
    $value = 99;
    echo json_encode([$out, $right]), "\n";
}

function main(): void
{
    pairs([], []);
    pairs([2, 3], ['one']);
    pairs([], ['one', 'two']);
    $a = [10, 20, 30, 40];
    $b = ['first' => 2, 'deleted' => 3, 100 => 4, -2 => 5];
    unset($a[0], $b['deleted']);
    pairs($a, $b);
    pairs($b, $a);
    pairs($a, $a);
    capturedPairs($a, $b, 555, 7, '/');
    pairRefs(8);

    $left = [['price' => 3, 'id' => 1], ['price' => 2, 'id' => 7]];
    $right = [['meta' => ['n' => 4]], []];
    $out = array_map(static fn(array $a, array $b): array => [
        'id' => $a['id'], 'cost' => $a['price'] * ($b['meta']['n'] ?? 1),
    ], $left, $right);
    echo json_encode($out), "\n";
    $values = [1, 2];
    $labels = ['first', new PairLabel()];
    $out = array_map(fn($a, $b) => ['id' => $a, 'text' => $a . ':' . $b], $values, $labels);
    echo json_encode($out), "\n";

    $big = [1, PHP_INT_MAX];
    $overflow = array_map(fn($a, $b) => $a + $b, $big, $values);
    echo gettype($overflow[1]), "\n";
    $small = array_map(static fn(int $a, int $b): int => min($a, $b), $values, $big);
    echo json_encode($small), "\n";
    try {
        $words = ['z', 'a'];
        $out = array_map(fn($a, $b): int => min($a, $b), $words, $words);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "invalid return\n";
    }
    $invalid = [3, []];
    try {
        $out = array_map(static fn(int $a, int $b): int => $a + $b, $values, $invalid);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "invalid second\n";
    }
    $right = [['enabled' => false], ['enabled' => true, 'name' => 'Bob']];
    $names = array_map(fn($a, $b) => $b['enabled'] ? $b['name'] : $a, $values, $right);
    echo json_encode($names), "\n";
}
?>
--EXPECT--
[]
[[2,"one"],[3,null]]
[[null,"one"],[null,"two"]]
[[20,2],[30,4],[40,5]]
[[2,20],[4,30],[5,40]]
[[20,20],[30,30],[40,40]]
[[29,41,52],["2\/20","4\/30","5\/40"],555]
[[{"first":1,"second":3},{"first":2,"second":8}],[3,99]]
[{"id":1,"cost":12},{"id":7,"cost":2}]
converted
[{"id":1,"text":"1:first"},{"id":2,"text":"2:tail"}]
double
[1,2]
invalid return
invalid second
[1,"Bob"]
