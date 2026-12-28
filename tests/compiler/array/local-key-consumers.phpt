--TEST--
Array conditions, string key deletion, static returns and computed slices preserve PHP value semantics
--FILE--
<?php
declare(strict_types=1);

function lookup(int $key, int $value): int
{
    static $cache = [1, 2, 'bad'];
    $cache[0] = $value;
    return $cache[$key];
}

function removeKey(array $a, string $key): void
{
    $copy = $a;
    unset($a[$key]);
    echo json_encode($a), '/', json_encode($copy), "\n";
}

function testFields(array $a, int $start): void
{
    $hits = 0;
    for ($i = 0; $i < 4; ++$i) {
        if (($i & 1) === 0 && isset($a['n']) && $a['n'] > 4) {
            ++$hits;
        }
    }
    echo $hits, '/', json_encode(array_slice($a, $start & 3, $start - 2)), "\n";
}

function main(): void
{
    echo lookup(0, 4), '/', lookup(0, 7), '/', lookup(1, 3), "\n";
    try {
        lookup(2, 1);
    } catch (TypeError $e) {
        echo "invalid return\n";
    }
    removeKey([1 => 3, '01' => 5], '1');
    removeKey([1 => 3, '01' => 5], '01');
    $n = std::any(8);
    testFields(['n' => &$n, 'k' => 2, 4], 1);
    testFields(['n' => '9', 2], 0);
    testFields([2, 3, 4, 5], 5);
    testFields(['n' => null, 4], 4);
}
?>
--EXPECT--
4/7/2
invalid return
{"01":5}/{"1":3,"01":5}
{"1":3}/{"1":3,"01":5}
2/{"k":2}
2/[]
0/[3,4,5]
0/{"n":null,"0":4}
