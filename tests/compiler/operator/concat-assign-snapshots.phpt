--TEST--
Concat assignment consumes each field and computed operand once, including on a failed append guard
--FILE--
<?php
declare(strict_types=1);

final class AppendSource implements ArrayAccess
{
    public int $calls = 0;
    public mixed $value;

    public function __get(string $name): mixed
    {
        ++$this->calls;
        return $this->value;
    }

    public function offsetGet(mixed $key): mixed
    {
        ++$this->calls;
        return $this->value;
    }

    public function offsetExists(mixed $key): bool { return true; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

final class AppendOnce
{
    public int $calls = 0;

    public function __toString(): string
    {
        if (++$this->calls > 1) {
            throw new RuntimeException('stop');
        }
        return 'one';
    }
}

function appendFields(mixed $out, mixed $row): void
{
    try {
        $copy = ($out .= $row->name);
        $out .= $row['key'];
        $out .= '[' . $row->name . ']';
        $out .= "({$row['key']})";
        echo $copy, '|';
    } catch (RuntimeException $e) {
        echo $e->getMessage(), '|';
    }
    echo $out, '|', $row->calls, "\n";
}

function appendBytes(mixed $out, mixed $row, int $index): void
{
    $before = $out;
    $out .= $row[$index];
    $typed = 'T';
    $typed .= $row[$index];
    echo bin2hex($before), '|', bin2hex($out), '|', bin2hex($typed), "\n";
}

function replaceAppendWord(string &$word): string
{
    echo 'change ';
    $word = 'new';
    return 'tail';
}

function appendOrdered(mixed $out, string $word): void
{
    $out .= $word . ':' . replaceAppendWord($word);
    echo $out, '|', $word, "\n";
}

function main(): void
{
    $row = new AppendSource();
    $row->value = 'x';
    appendFields('A', $row);
    $row->value = 7;
    appendFields(null, $row);
    $token = new AppendOnce();
    $row->value = $token;
    appendFields('B', $row);
    echo $token->calls, "\n";
    $shared = str_repeat('ab', 2);
    appendBytes($shared, [$shared], 0);
    appendBytes('x', "a\0\xff", -1);
    appendBytes('x', "a\0\xff", 1);
    appendOrdered('A', 'old');
    appendOrdered(12, 'old');
}
?>
--EXPECT--
Ax|Axx[x](x)|4
7|77[7](7)|8
stop|Bone|10
2
61626162|6162616261626162|5461626162
78|78ff|54ff
78|7800|5400
change Aold:tail|new
change 12old:tail|new
