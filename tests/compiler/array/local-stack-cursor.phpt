--TEST--
Local array operations preserve snapshots, aliases, insertion indices, pointer positions and exceptions
--FILE--
<?php
declare(strict_types=1);

function inspectStack(array $source): void {
    $a = $source;
    $out = [];
    $out[] = end($a);
    $out[] = key($a);
    $out[] = current($source);
    $out[] = prev($a);
    $out[] = next($a);
    $out[] = reset($a);
    $out[] = array_pop($a);
    $out[] = key($a);
    $out[] = current($a);
    $out[] = array_push($a, "tail");
    $out[] = $a;
    $out[] = array_shift($a);
    $out[] = key($a);
    $a[] = "next";
    echo json_encode([$out, $a, $source]), "\n";
}

function withAliases(mixed $value, mixed $a): void {
    $list = [&$value, 2, &$value];
    $head = array_shift($list);
    $tail = array_pop($list);
    array_push($list, $value);
    $value = 8;
    $alias = &$a;
    $before = $a;
    array_push($a, $a, $alias);
    $popped = array_pop($alias);
    echo json_encode([$list, $head, $tail, $a, $before, $popped]), "\n";
}

function invalidTarget(mixed $v): void {
    try { array_push($v, 1); } catch (TypeError $e) { echo "push "; }
    try { array_pop($v); } catch (TypeError $e) { echo "pop "; }
    try { array_shift($v); } catch (TypeError $e) { echo "shift "; }
    try { reset($v); } catch (TypeError $e) { echo "reset "; }
    try { current($v); } catch (TypeError $e) { echo "current "; }
    try { key($v); } catch (TypeError $e) { echo "key\n"; }
}

function activeIteration(mixed $items): void {
    $seen = [];
    foreach ($items as &$item) {
        $seen[] = $item;
        if ($item === 1) {
            array_shift($items);
        }
    }
    unset($item);
    echo json_encode([$seen, $items]), "\n";
}

function drainStack(int $size): void {
    $a = [];
    foreach (range(1, $size) as $i) {
        array_push($a, $i);
    }
    $sum = 0;
    while ($a) {
        $sum += array_pop($a);
    }
    echo $sum, " ", array_push($a), " ", json_encode($a), "\n";
}

function main(): void {
    inspectStack([]);
    inspectStack([1, null, false, 4]);
    inspectStack(['x' => 1, 12 => 'a', 'y' => 2, -2 => 'b', 3 => 4]);
    inspectStack([-5 => 1, -4 => 2]);
    $holes = [1, 2, 3, 4, 5];
    unset($holes[0], $holes[2]);
    inspectStack($holes);
    withAliases(7, [2]);
    $a = [1, 2];
    echo array_push($a, $a, $a, true, null), " ", json_encode($a), "\n";
    $full = [PHP_INT_MAX - 1 => 'start'];
    try { array_push($full, 'ok', 'overflow'); } catch (Error $e) {
        echo $e->getMessage(), " ", json_encode($full), "\n";
    }
    invalidTarget(42);
    activeIteration([1, 2, 3, 4]);
    drainStack(4096);
}
?>
--EXPECT--
[[false,null,false,false,false,false,null,null,false,1,["tail"],"tail",null],["next"],[]]
[[4,3,1,false,4,1,4,0,1,4,[1,null,false,"tail"],1,0],[null,false,"tail","next"],[1,null,false,4]]
[[4,3,1,"b",4,1,4,"x",1,5,{"x":1,"12":"a","y":2,"-2":"b","13":"tail"},1,0],{"0":"a","y":2,"1":"b","2":"tail","3":"next"},{"x":1,"12":"a","y":2,"-2":"b","3":4}]
[[2,-4,1,1,2,1,2,-5,1,2,{"-5":1,"-4":"tail"},1,0],["tail","next"],{"-5":1,"-4":2}]
[[5,4,2,4,5,2,5,1,2,3,{"1":2,"3":4,"4":"tail"},2,0],[4,"tail","next"],{"1":2,"3":4,"4":5}]
[[2,7],7,7,[2,[2]],[2],[2]]
6 [1,2,[1,2],[1,2],true,null]
Cannot add element to the array as the next element is already occupied {"9223372036854775806":"start","9223372036854775807":"ok"}
push pop shift reset current key
[[1,2,3,4],[2,3,4]]
8390656 0 []
