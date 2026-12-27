--TEST--
Integer column projections keep offset types, references and source order
--FILE--
<?php
declare(strict_types=1);

final class ColumnSource implements ArrayAccess
{
    public int $calls = 0;
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        return false;
    }
    public function offsetGet(mixed $key): mixed
    {
        echo is_int($key) ? "int($key) " : "other($key) ";
        ++$this->calls;
        if ($key === 2) { return ' XYZ '; }
        if ($key === 3) { throw new Exception('stop'); }
        return $this->calls;
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function columns(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = [$row[0], $row[2], $row[4] ?? 'none', $row[0]];
        $out[] = ['label' => trim($row[2]), 'id' => $row[0]];
        try {
            $out[] = [$row[0], $row[3], $row[2]];
        } catch (Exception $e) {
            echo $e->getMessage(), "\n";
        }
    }
    return $out;
}

function copiedColumns(mixed $first, mixed $name): void
{
    $rows = [[&$first, 1, &$name, [23], null], [3 => 17, 2 => ' zero ', 0 => 9, 4 => false]];
    $copy = columns($rows);
    $name = 'changed';
    $first = 123;
    $copy[2][1][] = 99;
    echo json_encode([$copy, $rows]), "\n";
}

function main(): void
{
    copiedColumns(7, " \tA\0B ");
    echo json_encode(columns(["x\0YZ", new ColumnSource()])), "\n";
}
?>
--EXPECT--
[[[7," \tA\u0000B ","none",7],{"label":"A\u0000B","id":7},[7,[23,99]," \tA\u0000B "],[9," zero ",false,9],{"label":"zero","id":9},[9,17," zero "]],[[123,1,"changed",[23],null],{"3":17,"2":" zero ","0":9,"4":false}]]
int(0) int(2) has(4) int(0) int(2) int(0) int(0) int(3) stop
[["x","Y","none","x"],{"label":"Y","id":"x"},["x","Z","Y"],[1," XYZ ","none",3],{"label":"XYZ","id":5}]
