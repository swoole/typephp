--TEST--
Column sums and integer predicate counts preserve Zend fallback behavior
--FILE--
<?php
function columnSum(array $rows): mixed {
    return array_sum(array_column($rows, 'score'));
}
function indexSum(array $rows, int $key): mixed {
    return array_sum(array_column($rows, $key));
}
function accepted(array $values, int $offset): int {
    return count(array_filter($values, fn($v) => ($v + $offset) % 3 === 0));
}
class ScoreRow {
    public function __isset(string $name): bool {
        echo "isset\n";
        return true;
    }
    public function __get(string $name): mixed {
        echo "get\n";
        return 7;
    }
}
function main(): void {
    $n = std::any(4);
    $rows = [['score' => &$n], [], ['score' => -1]];
    var_dump(columnSum($rows));
    $n = 6;
    var_dump(columnSum($rows));
    var_dump(columnSum([['score' => 2], new ScoreRow(), ['score' => '1.5']]));
    var_dump(is_float(columnSum([['score' => PHP_INT_MAX], ['score' => 1]])));
    var_dump(indexSum([[2, 3], ['1' => 4], [0]], 1));
    var_dump(accepted([], 2), accepted([1, 3, 7, -2], 2));
    var_dump(accepted(['1', 3, 7, -2], 2), accepted([&$n, 1], 0));
    try {
        accepted([3, []], 0);
    } catch (TypeError $e) {
        echo "type error\n";
    }
}
?>
--EXPECT--
int(3)
int(5)
isset
get
float(10.5)
bool(true)
int(7)
int(0)
int(3)
int(3)
int(1)
type error
