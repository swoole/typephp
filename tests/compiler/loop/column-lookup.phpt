--TEST--
Strict column lookup skips absent fields, preserves projected positions and processes later objects
--FILE--
<?php
declare(strict_types=1);

class LookupRecord
{
    public int $reads = 0;

    public function __isset(string $name): bool { return $name === 'id'; }
    public function __get(string $name): mixed
    {
        $this->reads++;
        return 9;
    }
}

function project(array $rows, string $needle): void
{
    for ($i = 0; $i < 2; $i++) {
        $pos = array_search($i + 1, array_column($rows, 'id'), true);
        $found = in_array($needle, array_column($rows, 'id'), true);
        echo json_encode([$pos, $found]), "\n";
    }
}

function main(): void
{
    $rows = [5 => [], 9 => ['id'=>'1'], 10 => ['id'=>1], 12 => ['id'=>1], 15 => ['id'=>null]];
    project($rows, '1');
    $object = new LookupRecord();
    $rows[] = $object;
    project($rows, '9');
    echo $object->reads, "\n";

    $data = ['a'=>null, 'b'=>0, 3=>'6'];
    $total = 0;
    $keys = ['a', 'b', '3', 'missing'];
    foreach ($keys as $item) {
        $key = (string) $item;
        $total += isset($data[$key]) ? $data[$key] : 2;
    }
    echo $total, "\n";
}
?>
--EXPECT--
[1,true]
[false,true]
[1,false]
[false,false]
4
10
