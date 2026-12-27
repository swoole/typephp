--TEST--
Captured predicate values preserve types, binary strings, argument scope and fallback ordering
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

function numericChecks(array $rows, int $row, int $key): void
{
    $range = array_filter($rows, static fn(array $r): bool => $r['n'] >= $row && $r['n'] < $key);
    $exact = array_find_key($rows, fn($r, $k) => $r['n'] === $row);
    $any = array_any($rows, fn($r, $k) => $k === $key);
    $all = array_all($rows, fn($r, $k) => $r['n'] !== $key);
    echo json_encode([$range, $exact, $any, $all]), "\n";
}

function textChecks(array $rows, string $source): void
{
    $first = array_find($rows, fn($r, $k) => str_starts_with($r['s'], $source));
    $last = array_find_key($rows, fn($r, $k) => str_ends_with($r['s'], $source));
    $inside = array_filter($rows, fn($r) => str_contains($r['s'], $source));
    $same = array_filter($rows, fn($r) => $r['s'] === $source);
    echo json_encode([$first, $last, $inside, $same]), "\n";
}

function shadowKey(array $rows, int $key): void
{
    $result = array_find_key($rows, fn($r, $key) => $r['n'] === $key);
    $greater = array_find_key($rows, fn($r, $key) => $r['n'] > $key);
    $member = array_any($rows, fn($r, $k) => in_array($r['n'], [$key], true));
    echo json_encode([$result, $greater, $member, $key]), "\n";
}

function shortCheck(array $rows, string $needle): void
{
    $result = array_any($rows, fn($r, $k) => isset($r['s']) && str_contains($r['s'], $needle));
    echo json_encode($result), "\n";
}

function fallbackCheck(array $rows, int $limit): void
{
    $out = array_filter($rows, fn($r) => $r['n'] > $limit);
    echo json_encode($out), "\n";
}

function missingText(array $rows, string $needle): void
{
    $key = array_find_key($rows, fn($r, $k) => $r['s'] === $needle);
    echo json_encode($key), "\n";
    try {
        $out = array_filter($rows, static fn(array $r): bool => str_contains($r['s'], $needle));
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "text error\n";
    }
}

function main(): void
{
    numericChecks([], 0, 4);
    numericChecks([-1 => ['n' => '2'], '02' => ['n' => 2], 3 => ['n' => 3]], 2, 3);
    numericChecks([['n' => 4], ['n' => 2], ['n' => 6]], 2, 5);
    textChecks(['a' => ['s' => "a\0b"], 'b' => ['s' => "\0b"], 8 => ['s' => "\0b!"]], "\0b");
    textChecks([['s' => ''], ['s' => 'xyz']], '');
    textChecks([['s' => '01'], ['s' => '1']], '1');
    shadowKey([['n' => 8], ['n' => 1]], 8);
    shortCheck([[], ['s' => 'ok'], ['s' => []]], 'ok');
    try {
        shortCheck([['s' => 'no'], ['s' => []]], 'ok');
    } catch (TypeError $e) {
        echo "type error\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    fallbackCheck([['n' => 3], [], ['n' => 7]], 2);
    missingText([['s' => 'z'], [], ['s' => 'x']], 'x');
    restore_error_handler();
}
?>
--EXPECT--
[[],null,false,true]
[{"-1":{"n":"2"},"02":{"n":2}},"02",true,false]
[[{"n":4},{"n":2}],1,false,true]
[{"s":"\u0000b"},"a",{"a":{"s":"a\u0000b"},"b":{"s":"\u0000b"},"8":{"s":"\u0000b!"}},{"b":{"s":"\u0000b"}}]
[{"s":""},0,[{"s":""},{"s":"xyz"}],[{"s":""}]]
[{"s":"1"},0,[{"s":"01"},{"s":"1"}],{"1":{"s":"1"}}]
[1,0,true,8]
true
type error
Undefined array key "n"
{"0":{"n":3},"2":{"n":7}}
Undefined array key "s"
2
Undefined array key "s"
text error
