--TEST--
Widen integers to float, preserve source references and keep exact generic contracts
--FILE--
<?php
declare(strict_types=1);

class Measurement {
    public float $value;
}
function readFloat(float $value): float { return $value; }
function returnFloat(): float { return 3; }
function apply(std::func<(float): float> $fn): void {
    var_dump($fn(3));
}
function put(std::list<int> &$ids, mixed $value): void {
    $ids[] = $value;
}
function main(): void {
    $measurement = new Measurement();
    $measurement->value = 3;
    var_dump(readFloat(3), returnFloat(), $measurement->value);
    $id = std::any(7);
    $raw = [&$id, 4.5];
    $points = std::list<float>($raw);
    $vec = std::vector<float>($raw);
    $id = 10;
    var_dump($points[0], $vec[0], $raw[0]);
    $n = 3;
    $nums = std::dict<string, float>(["n" => $n]);
    var_dump($nums['n']);
    $ids = std::list<int>();
    put($ids, 2);
    try { put($ids, "2"); } catch (TypeError $e) { echo "rejected\n"; }
    var_dump(count($ids));
    apply(fn(float $value): float => $value);
}
?>
--EXPECT--
float(3)
float(3)
float(3)
float(7)
float(7)
int(10)
float(3)
rejected
int(1)
float(3)
