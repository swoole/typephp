--TEST--
Selected array keys and indexed key lengths preserve coercion, holes and observable conditions
--FILE--
<?php
declare(strict_types=1);

function choose(int &$calls): bool
{
    return (++$calls & 1) !== 0;
}

function selected(array $data): void
{
    $present = 0;
    $sum = 0;
    $calls = 0;
    for ($i = 0; $i < 4; ++$i) {
        $sum += $data[($i & 1) ? 'a' : 'b'] ?? 7;
        $present += isset($data[($i & 1) ? 'a' : 'b']) ? 1 : 0;
        $sum += $data[($i & 1) ? '0' : '00'] ?? 5;
        $sum += $data[choose($calls) ? 'a' : 'b'] ?? 9;
    }
    echo "$sum $present $calls\n";
}

function keyLength(array $data): void
{
    $total = 0;
    for ($i = 0; $i < 3; ++$i) {
        $total += strlen(array_keys($data)[1]);
    }
    echo $total, "\n";
}

function main(): void
{
    selected(['a' => 4, 'b' => null, 0 => 2, '00' => 1]);
    selected(['b' => '3']);
    keyLength(['a' => 1, 'bcd' => 2]);
    try {
        keyLength([1, 2]);
    } catch (TypeError $e) {
        echo "integer key\n";
    }
    $data = ['a' => 1, 'b' => 2, 'cdef' => 3];
    unset($data['b']);
    keyLength($data);
}
?>
--EXPECT--
54 2 4
64 2 4
9
integer key
12
