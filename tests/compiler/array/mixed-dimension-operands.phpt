--TEST--
Mixed field lengths and numeric operands preserve offsets, references and read order
--FILE--
<?php
declare(strict_types=1);

final class FieldReader implements ArrayAccess {
    public function offsetExists(mixed $offset): bool { echo "unexpected isset\n"; return true; }
    public function offsetGet(mixed $offset): mixed {
        echo "[", $offset, "]";
        if ($offset === 'fail') { throw new RuntimeException('stop'); }
        return $offset === 'n' ? 5 : "x\0y";
    }
    public function offsetSet(mixed $offset, mixed $value): void {}
    public function offsetUnset(mixed $offset): void {}
}

function inspectRow(mixed $row, string $key, int $index): void {
    echo strlen($row[$key]), ' ', strlen($row[$index]), ' ', strlen($row['0']), "\n";
    echo 2 + $row['n'], ' ', $row['n'] * strlen($row[$key]), "\n";
}

function replaceNumber(mixed &$n): int {
    $n = 100;
    return 3;
}

function readBeforeWrite(mixed $row, mixed &$n): void {
    echo $row['n'] + replaceNumber($n), ' ', $row['n'], "\n";
}

function checkErrors(mixed $row): void {
    try {
        echo strlen($row['fail']);
    } catch (Throwable $e) {
        echo get_class($e), "\n";
    }
    try {
        echo $row['fail'] + $row['n'];
    } catch (Throwable $e) {
        echo get_class($e), "\n";
    }
}

function inspectReferences(mixed $name, mixed $n): void {
    $row = ['name' => &$name, 0 => 'abc', 'n' => &$n];
    inspectRow($row, 'name', 0);
    $name = 'changed';
    inspectRow($row, 'name', 0);
    readBeforeWrite($row, $n);
}

function main(): void {
    inspectReferences("A\0BC", 7);
    inspectRow(['name' => '', 0 => 'w', 'n' => '12'], 'name', 0);
    inspectRow(new FieldReader(), 'name', 0);
    checkErrors(new FieldReader());
    checkErrors(['fail'=>[], 'n'=>4]);
}
?>
--EXPECT--
4 3 3
9 28
7 3 3
9 49
10 100
0 1 1
14 0
[name]3 [0]3 [0]3
[n]7 [n][name]15
[fail]RuntimeException
[fail]RuntimeException
TypeError
TypeError
