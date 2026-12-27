--TEST--
Dynamic slices stream nonnegative bounds and keep negative offsets and lengths relative to each filtered result
--FILE--
<?php
function inputValues(): std::vector<int> {
    echo "source\n";
    return std::vector<int>([1, 2, 3, 4, 5, 6, 7, 8]);
}
function page(std::vector<int> $v, int $offset, int $limit): std::vector<int> {
    return $v->filter(fn(int $n): bool => $n % 2 === 0)
             ->slice($offset, $limit)->map(fn(int $n): int => $n * 10);
}
function checkPage(std::vector<int> $v, int $offset, int $limit): void {
    $result = page($v, $offset, $limit);
    $even = $v->filter(fn(int $n): bool => $n % 2 === 0);
    $part = $even->slice($offset, $limit);
    $expected = $part->map(fn(int $n): int => $n * 10);
    if ($result->count() !== $expected->count()) {
        throw new RuntimeException('size');
    }
    for ($i = 0; $i < $result->count(); ++$i) {
        if ($result[$i] !== $expected[$i]) {
            throw new RuntimeException('value');
        }
    }
}
function queries(std::vector<int> $v, int $offset, int $limit): void {
    var_dump($v->filter(fn(int $x): bool => $x > 2)->slice($offset, $limit)->count());
    var_dump($v->filter(fn(int $x): bool => $x > 2)->slice($offset, $limit)->isEmpty());
    var_dump($v->filter(fn(int $x): bool => $x > 2)->slice($offset, $limit)->indexOf(5));
    var_dump($v->filter(fn(int $x): bool => $x > 2)->slice($offset, $limit)->contains(6));
    try {
        var_dump($v->filter(fn(int $x): bool => $x > 2)->slice($offset, $limit)->last());
    } catch (UnderflowException $e) {
        echo "empty\n";
    }
}
function nested(std::vector<int> $v, int $start, int $a, int $b): int {
    return $v->slice($start, -1)->filter(fn(int $n): bool => $n > 1)
             ->slice($a, 4)->map(fn(int $n): uint8 => $n * 100)
             ->filter(fn(uint8 $n): bool => $n > 50)->slice(0, $b)
             ->reduce(fn(int $s, uint8 $n): int => $s + $n, 1);
}
function calculatePage(std::vector<int> $v, int $page, int $size): int {
    return $v->filter(fn(int $n): bool => $n % 2 === 0)
             ->slice(($page - 1) * $size, $size)->first();
}
function traceBound(int $v): int {
    echo "bound\n";
    return $v;
}
function main(): void {
    $v = inputValues();
    for ($o = -6; $o <= 6; ++$o) {
        for ($l = -6; $l <= 6; ++$l) {
            checkPage($v, $o, $l);
        }
    }
    echo "pages ok\n";
    queries($v, 1, 3);
    queries($v, -5, -2);
    queries($v, 2, 0);
    var_dump(nested($v, -7, 0, 2), nested($v, -7, -6, 2), nested($v, -7, 0, -1));
    var_dump(calculatePage($v, 2, 2), calculatePage($v, 0, 2));
    $words = std::vector<string>(['skip', 'a', 'b', 'c']);
    $bits = std::vector<bool>([false, true, true]);
    for ($o = 1; $o >= -2; $o -= 3) {
        var_dump($words->filter(fn(string $s): bool => $s !== 'skip')->slice($o)->first());
        var_dump($bits->filter(fn(bool $b): bool => true)->slice($o)->contains(true));
    }
    $n = -2;
    $part = inputValues()->filter(fn(int $x): bool => $x % 2 === 0)->slice($n);
    var_dump($part->first(), $part->last());
    $a = std::array<float32, 4>([1.0, 16777216.0, 2.0, 3.0]);
    for ($i = 1; $i >= -3; $i -= 4) {
        var_dump($a->filter(fn(float32 $x): bool => $x > 0.0)->slice($i, 1)
                   ->map(fn(float32 $x): float32 => $x + 1.0)->first() === 16777216.0);
    }
    $matrix = std::array<int, [2, 2]>([[1, 2], [3, 4]]);
    $idx = 0;
    $value = $matrix[$idx++]->filter(fn(int $x): bool => true)->slice($idx)->first();
    var_dump($idx, $value);
    $p = $v->filter(fn(int $x): bool => $x > 0)->slice(traceBound(2), 1);
    var_dump($p->first());
}
?>
--EXPECT--
source
pages ok
int(3)
bool(false)
int(1)
bool(true)
int(6)
int(3)
bool(false)
int(1)
bool(true)
int(6)
int(0)
bool(true)
int(-1)
bool(false)
empty
int(345)
int(345)
int(345)
int(6)
int(6)
string(1) "b"
bool(true)
string(1) "b"
bool(true)
source
int(6)
int(8)
bool(true)
bool(true)
int(1)
int(2)
bound
int(3)
