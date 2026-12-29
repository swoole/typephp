--TEST--
Array reference updates and column sums respect copies, inherited properties and magic access
--FILE--
<?php
class Metrics {
    public int $score = 5;
    public static array $totals = [];
}
class Batch extends Metrics {
    public array $data = ['a' => 2];
}
class Computed {
    public function __isset(string $name): bool {
        echo "isset ", $name, "\n";
        return true;
    }
    public function __get(string $name): mixed {
        echo "read ", $name, "\n";
        return $name === 'score' ? 6 : ['a' => 9];
    }
}
function subtractAt(array &$data, int $delta): void {
    $data[2] = ($data[2] ?? 42) - $delta;
}
function changeAt(array &$data, string $key, int $delta): void {
    $data[$key] = ($data[$key] ?? 7) + $delta;
}
function main(): void {
    $batch = new Batch();
    $snapshot = $batch->data;
    $items = [$batch, $batch];
    $key = 'a';
    for ($i = 0; $i < 3; ++$i) {
        changeAt($items[$i & 1]->data, $key, $i + 1);
        subtractAt(Metrics::$totals, $i + 1);
    }
    echo json_encode([$snapshot, $batch->data, Metrics::$totals]), "\n";
    $items = [new Metrics(), $batch, new Computed()];
    $sum = 0;
    for ($i = 0; $i < 3; ++$i) {
        $sum += $items[$i]->data[$key] ?? 7;
    }
    for ($i = 0; $i < 1; ++$i) {
        $sum += array_sum(array_column($items, 'score'));
    }
    echo $sum, "\n";
    $items[0]->score = 1;
    $items = [$items[0], $batch, ['score' => 3]];
    for ($i = 0; $i < 2; ++$i) {
        $sum += array_sum(array_column($items, 'score'));
    }
    echo $sum, "\n";
}
?>
--EXPECT--
[{"a":2},{"a":8},{"2":36}]
isset data
read data
isset score
read score
40
58
