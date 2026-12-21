--TEST--
Array string append preserves COW, snapshots, reference writes and missing-key diagnostics
--FILE--
<?php
declare(strict_types=1);

function changeConcatKey(string &$key): string
{
    $key = 'after';
    return '!';
}

final class ConcatSuffix
{
    public function __toString(): string { return 'object'; }
}

function main(): void
{
    $a = ['text' => 'a', 0 => 'zero', '00' => 'two', "x\0y" => 'key'];
    $original = $a;
    $a['text'] .= $a['text'];
    $a['0'] .= $a['text'];
    $a['00'] .= "\0";
    $a["x\0y"] .= '!';
    $result = ($a['text'] .= 'b');
    $a['text'] .= 'c';
    echo json_encode([$original, $a, $result]), "\n";

    $values = ['before' => 'A', 'after' => 'B'];
    $key = 'before';
    $values[$key] .= changeConcatKey($key);
    $key = 'before';
    $values[substr($key, 0)] .= changeConcatKey($key);
    echo json_encode($values), "\n";

    $src = ['entry' => 'ref'];
    $alias =& $src['entry'];
    $shared = $src;
    $src['entry'] .= '!';
    $src['entry'] .= new ConcatSuffix();
    echo json_encode([$src, $shared, $alias]), "\n";

    $fields = [0 => 'first', 1 => 42, 2 => null];
    $fields[0] .= 5;
    $fields[1] .= '!';
    $fields[2] .= 'suffix';
    echo json_encode($fields), "\n";

    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    $missing = [];
    $missing['slot'] .= 'new';
    $missing[2] .= 'entry';
    restore_error_handler();
    echo json_encode($missing), "\n";

    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        throw new RuntimeException($message);
    });
    try {
        $missing['failed'] .= 'unreachable';
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    restore_error_handler();
    echo json_encode($missing), "\n";
}
?>
--EXPECT--
[{"text":"a","0":"zero","00":"two","x\u0000y":"key"},{"text":"aabc","0":"zeroaa","00":"two\u0000","x\u0000y":"key!"},"aab"]
{"before":"A!","after":"B!"}
[{"entry":"ref!object"},{"entry":"ref!object"},"ref!object"]
["first5","42!","suffix"]
Undefined array key "slot"
Undefined array key 2
{"slot":"new","2":"entry"}
Undefined array key "failed"
{"slot":"new","2":"entry"}
