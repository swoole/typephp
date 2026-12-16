--TEST--
Zend callback arguments keep scalar snapshots, property type checks and writes before exceptions
--FILE--
<?php
declare(strict_types=1);

class CallbackValues {
    public int $n = 2;
    public float $f = 1.25;

    public static function scale(float &$number, int $key): void {
        $number *= $key + 2;
    }
}

function increase(int &$number, int $key, int $delta): void {
    $number += $delta;
    if ($key === 1) {
        throw new RuntimeException('stop');
    }
}

function invertFlag(bool &$flag, int $key): void {
    $flag = !$flag;
}

function decorate(string $text, string $suffix = '!'): string {
    return $text . $suffix;
}

function widen(float $value): float {
    return $value + 0.5;
}

function main(): void {
    $values = new CallbackValues();
    $numbers = [&$values->n, 10, 15];
    try {
        array_walk($numbers, 'increase', 5);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), " ", json_encode($numbers), " ", $values->n, "\n";
    }
    $floats = [&$values->f, 2.5];
    array_walk($floats, [CallbackValues::class, 'scale']);
    echo json_encode($floats), " ", $values->f, "\n";
    $flags = [false, true];
    array_walk($flags, 'invertFlag');
    echo json_encode($flags), "\n";
    echo json_encode(array_map('widen', [2, 1.25])), "\n";
    $words = ["hi", "x\0y"];
    echo json_encode(array_map('decorate', $words)), " ", json_encode($words), "\n";
    try {
        array_map('decorate', [new stdClass()]);
    } catch (TypeError $e) {
        echo "type error\n";
    }
}
?>
--EXPECT--
stop [7,15,15] 7
[2.5,7.5] 2.5
[true,false]
[2.5,1.75]
["hi!","x\u0000y!"] ["hi","x\u0000y"]
type error
