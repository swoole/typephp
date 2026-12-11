--TEST--
Closure value captures are fresh invocation snapshots while references and object identities remain shared
--FILE--
<?php
function snapshotIdentity(mixed $value): mixed { return $value; }
function snapshotCallTwice(Closure $callback): array { return [$callback(), $callback()]; }
function snapshotEscaped(array $value): Closure {
    return static function () use ($value): array {
        $value[] = 3;
        return $value;
    };
}
function main(): void {
    $number = 0;
    $scalar = static function () use ($number): int { return ++$number; };
    echo json_encode([$scalar(), $scalar(), $number]), "\n";
    $text = 'a';
    $string = static function () use ($text): string { $text .= '!'; return $text; };
    echo json_encode([$string(), $string(), $text]), "\n";
    $value = [0];
    $array = static function () use ($value): array { $value[0]++; return $value; };
    echo json_encode([$array(), $array(), $value]), "\n";
    $mixed = snapshotIdentity([0]);
    $dynamic = static function () use ($mixed): array { $mixed[] = 1; return $mixed; };
    echo json_encode([$dynamic(), $dynamic(), $mixed]), "\n";
    $counter = snapshotIdentity(0);
    $reference = static function () use (&$counter): int { return ++$counter; };
    echo json_encode([$reference(), $reference(), $counter]), "\n";
    $cell = snapshotIdentity(0);
    $withReference = [&$cell];
    $nestedReference = static function () use ($withReference): int { return ++$withReference[0]; };
    echo json_encode([$nestedReference(), $nestedReference(), $cell]), "\n";
    $original = [1];
    $escaped = snapshotEscaped($original);
    $original[] = 2;
    $clone = clone $escaped;
    unset($escaped);
    echo json_encode(snapshotCallTwice($clone)), "\n";
    echo json_encode($original), "\n";
}
?>
--EXPECT--
[1,1,0]
["a!","a!","a"]
[[1],[1],[0]]
[[0,1],[0,1],[0]]
[1,2,2]
[1,2,2]
[[1,3],[1,3]]
[1,2]
