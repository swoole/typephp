--TEST--
Membership callbacks preserve strictness, numeric strings, sparse lists, short circuits and fallback effects
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class MemberName
{
    public function __toString(): string
    {
        echo "convert\n";
        return 'a';
    }
}

function memberships(array $rows, array $values): void
{
    $a = array_filter($rows, fn($r) => in_array($r['name'], $values, true));
    $b = array_map(static function ($r) use ($values) { return in_array($r['name'], $values); }, $rows);
    $c = array_map(fn($r) => [in_array(2, $r['tags'], true), in_array('a', $r['extra'] ?? [], true)], $rows);
    $d = array_find_key($rows, fn($r, $k) => in_array($k, $values, true) && in_array($r['name'], $r['tags'], true));
    $n = array_reduce($rows, fn($s, $r) => $s + (in_array($r['name'] ?? 'a', $values, true) ? 1 : 0), 0);
    echo json_encode([array_keys($a), $b, $c, $d, $n]), "\n";
}

function main(): void
{
    memberships([], []);
    $rows = [
        'a' => ['name' => '02', 'tags' => ['02', 2], 'extra' => ['a']],
        '02' => ['name' => '2', 'tags' => ['2'], 'extra' => null],
        1 => ['name' => "x\0y", 'tags' => [2, false, "x\0y"]],
        3 => ['name' => 'a', 'tags' => []],
    ];
    memberships($rows, ['2', "x\0y", 'a']);
    memberships($rows, [2, false, '02', null, 'a']);
    memberships($rows, []);
    $holder = ['02'];
    $sparse = ['a', 2, &$holder[0]];
    unset($sparse[1]);
    memberships($rows, $sparse);
    memberships($rows, ['first' => 'a', 'last' => '2']);
    $objects = [['tags' => ['a']], ['tags' => [new MemberName()]]];
    echo json_encode(array_any($objects, fn($r, $k) => $k >= 0 && in_array('a', $r['tags']))), "\n";
    echo json_encode(array_map(fn($r) => in_array('a', $r['tags']), $objects)), "\n";
    $bad = [['tags' => []], ['tags' => false]];
    try {
        echo json_encode(array_map(fn($r) => in_array(1, $r['tags'], true), $bad)), "\n";
    } catch (TypeError $e) {
        echo "invalid list\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [['name' => 'a'], []];
    echo json_encode(array_map(fn($r) => in_array($r['name'], $r['tags'] ?? [], true), $missing)), "\n";
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],null,0]
[["02",1,3],{"a":true,"02":true,"1":true,"3":true},{"a":[true,true],"02":[false,false],"1":[true,false],"3":[false,false]},"a",3]
[["a",3],{"a":true,"02":true,"1":false,"3":true},{"a":[true,true],"02":[false,false],"1":[true,false],"3":[false,false]},"a",2]
[[],{"a":false,"02":false,"1":false,"3":false},{"a":[true,true],"02":[false,false],"1":[true,false],"3":[false,false]},null,0]
[["a",3],{"a":true,"02":true,"1":false,"3":true},{"a":[true,true],"02":[false,false],"1":[true,false],"3":[false,false]},"a",2]
[["02",3],{"a":true,"02":true,"1":false,"3":true},{"a":[true,true],"02":[false,false],"1":[true,false],"3":[false,false]},"a",2]
true
convert
[true,true]
invalid list
2 Undefined array key "name"
[false,false]
