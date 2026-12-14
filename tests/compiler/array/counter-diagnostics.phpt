--TEST--
Counter writes warn once on a missing key and respect reentrant error handlers
--FILE--
<?php
function bumpCounter(array $counts, mixed $key): array
{
    $counts[$key]++;
    return $counts;
}

function counterOffset(mixed $offset): mixed { return $offset; }

function main(): void
{
    $notices = [];
    set_error_handler(function (int $level, string $message, string $file, int $line) use (&$notices): bool {
        if ($level === E_DEPRECATED) {
            $notices[] = $message;
        } elseif ($level === E_WARNING) {
            echo $message, "\n";
        }
        return true;
    });
    $counts = [1, 2, 3];
    unset($counts[1]);
    $counts[1]++;
    $counts['missing'] += 3;
    $counts['missing']++;
    $counts['-5'] -= 7;
    echo json_encode($counts), "\n";
    echo json_encode(bumpCounter(['' => 10], null)), "\n";
    echo json_encode(bumpCounter([1 => 20], 1.75)), "\n";
    restore_error_handler();

    var_dump(count($notices) === (PHP_VERSION_ID >= 80500 ? 2 : 1));

    $values = ['keep' => 2];
    set_error_handler(function (int $level, string $message, string $file, int $line) use (&$values): bool {
        $values = ['replace' => 50];
        return true;
    });
    $values['other']++;
    echo json_encode($values), "\n";
    $values = [1 => 4];
    $fraction = counterOffset(1.75);
    $values[$fraction]++;
    restore_error_handler();
    echo json_encode($values), "\n";

    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        throw new RuntimeException($message);
    });
    $empty = [];
    try { $empty[8] += 2; } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    restore_error_handler();
    var_dump($empty);
}
?>
--EXPECT--
Undefined array key 1
Undefined array key "missing"
Undefined array key -5
{"0":1,"2":3,"1":1,"missing":4,"-5":-7}
{"":11}
{"1":21}
bool(true)
{"replace":50}
{"replace":50}
Undefined array key 8
array(0) {
}
