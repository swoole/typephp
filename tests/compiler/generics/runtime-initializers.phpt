--TEST--
Std container constructors consume runtime arrays once and copy matching containers
--FILE--
<?php
function input(): array
{
    echo "read\n";
    return ['numbers' => [10, 20], 'matrix' => [[1, 2], [3, 4]]];
}

function from_array(array $data): std::vector<int>
{
    return std::vector<int>($data);
}

function first(std::vector<int> $v): int
{
    return $v[0];
}

function copies($box): void
{
    $shared = $box->toStdVector(Type::Int);
    $copy = std::vector<int>($box);
    $copy[0] = 99;
    $shared[] = 30;
    var_dump($shared[0], count($copy));
}

function main(): void
{
    $data = [10, 20];
    $v = std::vector<int>($data);
    copies($v);
    var_dump($v[2], count($data));
    $copy = std::vector<int>($v);
    $copy[0] = 55;
    $v[] = 40;
    var_dump($v[0], count($copy));
    $from_call = std::vector<int>(from_array($data));
    var_dump(first(std::vector<int>(input()['numbers'])), $from_call[1]);
    $a = std::array<int, [2, 2]>(input()['matrix']);
    $b = std::array<int, [2, 2]>($a);
    $b[1][1] = 99;
    var_dump($a[1][1], $b[1][1]);
    $row = std::array<int, 2>($a[1]);
    $row[0] = 77;
    var_dump($a[1][0], $row[0]);
    $m = std::map<int, int>($data);
    $o = std::orderedMap<int, int>($data);
    $m2 = std::map<int, int>($m);
    $o2 = std::orderedMap<int, int>($o);
    $m[0] = 77;
    $o[1] = 88;
    var_dump($m2[0], $o2[1]);
    $x = std::map<int, string>(['a', 'b']);
    $y = std::orderedMap<int, string>(['c', 'd']);
    var_dump($x[0], $y[1]);
    $pairs = ['b' => 2, 'a' => 1, '01' => 3];
    $names = std::map<string, int>($pairs);
    $sorted = std::orderedMap<string, int>($pairs);
    var_dump($names['01']);
    foreach ($sorted as $key => $value) {
        echo $key . '=' . $value . "\n";
    }
}
?>
--EXPECT--
int(10)
int(2)
int(30)
int(2)
int(10)
int(3)
read
int(10)
int(20)
read
int(4)
int(99)
int(3)
int(77)
int(10)
int(20)
string(1) "a"
string(1) "d"
int(3)
01=3
a=1
b=2
