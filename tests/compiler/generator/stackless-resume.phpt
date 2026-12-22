--TEST--
generator resumes in the correct loop and preserves keys, locals and return values
--FILE--
<?php
function walk_rows(array $rows, int $rounds): iterable
{
    $count = 0;
    for ($i = 0; $i < $rounds; $i++) {
        foreach ($rows as $key => $value) {
            if ($value < 0) {
                continue;
            }
            yield $key => $value + $i;
            $count++;
            if ($value === 5) {
                break;
            }
        }
        yield $count;
    }
    return $count;
}

function offsets(): iterable
{
    $i = 4;
    do {
        yield $i++ => $i++;
    } while ($i < 8);
    yield;
    return $i;
}

function main(): void
{
    $rows = [1, 2, 'skip' => -1, 'last' => 5, 9];
    unset($rows[0]);
    $g = walk_rows($rows, 2);
    $g->rewind();
    $rows[1] = 42;
    foreach ($g as $key => $value) {
        echo $key, '=', $value, "\n";
    }
    var_dump($g->getReturn());
    $o = offsets();
    var_dump($o->key(), $o->current(), $o->send('ignored'), $o->key());
    $o->next();
    var_dump($o->valid(), $o->key(), $o->current());
    $o->next();
    var_dump($o->getReturn());
}
?>
--EXPECT--
1=2
last=5
2=2
1=3
last=6
3=4
int(4)
int(4)
int(5)
int(7)
int(6)
bool(true)
int(7)
NULL
int(8)
