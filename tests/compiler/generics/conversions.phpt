--TEST--
Generic list and dict conversions share checked keyword semantics and evaluate their source once
--FILE--
<?php
function source(): array
{
    echo "source\n";
    return ['ids' => [1, 2], 'scores' => ['a' => 3]];
}

function sum_ids(std::list<int> $ids): int
{
    return $ids[0] + $ids[1];
}

function scores(array $raw): std::dict<string, int>
{
    return std::dict<string, int>($raw['scores']);
}

function main(): void
{
    $raw = source();
    $list = std::list<int>($raw['ids']);
    $copy = std::list<int>($list);
    $copy[] = 4;
    $dict = scores($raw);
    var_dump(count($list), $copy[2], $dict['a']);
    $counts = $raw['scores']->toStdDict(Type::Str, Type::Int);
    var_dump($counts['a']);
    var_dump(sum_ids($raw['ids']->toStdList(Type::Int)));
    var_dump(sum_ids(std::list<int>(source()['ids'])));
    $dynamic = std::any(['k' => 9]);
    $converted = std::dict<string, int>($dynamic);
    var_dump($converted['k']);
    try {
        $bad = [1, 'two'];
        std::list<int>($bad);
    } catch (TypeError $e) {
        echo "bad value\n";
    }
    try {
        $badKeys = ['123' => 1];
        std::dict<string, int>($badKeys);
    } catch (TypeError $e) {
        echo "bad key\n";
    }
}
?>
--EXPECT--
source
int(2)
int(4)
int(3)
int(3)
int(3)
source
int(3)
int(9)
bad value
bad key
