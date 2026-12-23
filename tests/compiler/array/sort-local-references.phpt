--TEST--
Sorting local arrays keeps copy-on-write, key order, cursor state and exceptions
--FILE--
<?php
function main(): void
{
    for ($i = 0; $i < 2; $i++) {
        $keys = [$i % 3, 1, 0];
        $values = [5, 3, 4];
        $before = $values;
        array_multisort($keys, $values);
        echo implode(',', $keys), ' ', implode(',', $values), ' ', implode(',', $before), "\n";
        $keys[] = 8;
        sort($keys, SORT_NUMERIC);
        echo implode(',', $keys), ' ', iterator_count(new ArrayIterator($values)), "\n";
    }
    $words = ['x10', 'x2', 'x111'];
    natsort($words);
    var_dump(strlen(reset($words)), strlen(next($words)), strlen(current($words)),
        strlen(end($words)), strlen(prev($words)));
    echo implode(',', array_keys($words)), "\n";
    $short = [1];
    try {
        array_multisort($words, $short);
    } catch (ValueError $e) {
        echo "inconsistent sizes\n";
    }
}
?>
--EXPECT--
0,0,1 4,5,3 5,3,4
0,0,1,8 3
0,1,1 4,3,5 5,3,4
0,1,1,8 3
int(2)
int(3)
int(3)
int(4)
int(3)
1,0,2
inconsistent sizes
