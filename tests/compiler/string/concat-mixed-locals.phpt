--TEST--
Mixed local concatenation retains binary bytes, integer extremes, COW and conversion order
--FILE--
<?php
declare(strict_types=1);

final class ConcatToken {
    public int $calls = 0;
    public function __construct(public string $name) {}
    public function __toString(): string {
        ++$this->calls;
        if ($this->name === 'bad') {
            throw new RuntimeException('stopped');
        }
        return $this->name . $this->calls;
    }
}

function concatPairValues(mixed $a, mixed $b, int $id): void {
    echo $a . ':' . $b . '/' . $id, '|', "$a:$b/$id", "\n";
}

function concatWrapped(mixed $v): void {
    echo bin2hex("A\0" . $v . "\0B"), '|', bin2hex("A\0{$v}\0B"), "\n";
}

function appendValues(string $out, mixed $v, mixed $end): void {
    $copy = $out;
    try {
        $out .= '[' . $v . ']' . $end;
        $out .= "{$v}:{$end}";
    } catch (RuntimeException $e) {
        echo $e->getMessage(), '|';
    }
    echo $copy, '|', $out, "\n";
}

function main(): void {
    foreach (["a\0b", '', PHP_INT_MIN, PHP_INT_MAX, 0, true, false, null, 2.5] as $v) {
        concatWrapped($v);
    }
    concatPairValues(PHP_INT_MIN, 'abc', 12);
    concatPairValues(true, null, -1);
    $a = new ConcatToken('a');
    $b = new ConcatToken('b');
    concatPairValues($a, $b, 0);
    concatWrapped($a);
    $bad = new ConcatToken('bad');
    try {
        concatWrapped($bad);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    appendValues('pre', $bad, $b);
    echo $a->calls, '/', $b->calls, '/', $bad->calls, "\n";
    $text = str_repeat('ab', 2);
    appendValues($text, $text, true);
    appendValues('p', PHP_INT_MIN, PHP_INT_MAX);
    concatReference(42);
}

function concatReference(mixed $n): void {
    $row = [&$n];
    foreach ($row as $v) {
        concatPairValues($v, $v, 1);
    }
    $saved = "id:" . $n;
    $row[0] = 99;
    echo $saved, '|', "id:$n", '|';
    echo $v, "\n";
}
?>
--EXPECT--
41006100620042|41006100620042
41000042|41000042
41002d393232333337323033363835343737353830380042|41002d393232333337323033363835343737353830380042
4100393232333337323033363835343737353830370042|4100393232333337323033363835343737353830370042
4100300042|4100300042
4100310042|4100310042
41000042|41000042
41000042|41000042
4100322e350042|4100322e350042
-9223372036854775808:abc/12|-9223372036854775808:abc/12
1:/-1|1:/-1
a1:b1/0|a2:b2/0
410061330042|410061340042
stopped
stopped|pre|pre
4/2/2
abab|abab[abab]1abab:1
p|p[-9223372036854775808]9223372036854775807-9223372036854775808:9223372036854775807
42:42/1|42:42/1
id:42|id:99|42
