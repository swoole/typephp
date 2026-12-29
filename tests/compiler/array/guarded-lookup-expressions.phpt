--TEST--
Nested lookups preserve numeric keys, strict comparisons, lazy defaults and closure snapshots
--FILE--
<?php
class LookupState {
    public const TABLE = [1 => 20, '01' => 30];
    public array $data = [1 => 0, '01' => 2, 'n' => null, 's' => '0'];
    public ?int $extra = null;
    public int $value = 3;
}
function nextDefault(): int {
    static $calls = 0;
    return ++$calls;
}
function staticRead(string $key): int {
    static $table = ['x' => 4, 'y' => null];
    return $table[$key] ?? 9;
}
function scaleUp(int $x): int { return $x * 2; }
function scaleDown(int $x): int { return $x - 1; }
function main(): void {
    $o = new LookupState();
    $keys = ['1', '01', 'n', 's', 'missing'];
    $strings = [1 => "x\0", '01' => 'xyz', 'n' => null];
    $array = [1 => 2, '01' => 8, 'n' => null];
    $sum = 0;
    $name = 'scaleUp';
    for ($i = 0; $i < 5; ++$i) {
        $key = (string) $keys[$i];
        $sum += ($o->data[$key] ?? 7) * 2 + ($o->extra ?? 1);
        $sum += $o->data[$key] ?? nextDefault();
        $sum += LookupState::TABLE[$key] ?? 4;
        $sum += strlen($strings[$keys[$i]] ?? 'none');
        $sum += match (true) {
            isset($array[$key]) && $array[$key] > 3 => 1,
            isset($array[$key]) => 2, default => 3,
        };
        if ($i < 4) {
            $sum += $o->data[$key] !== 0 ? $o->data[$key] : 7;
        }
        if (($o->value & 1) && ($o->data['01'] > 0) && $o->extra !== null) {
            $sum += 50;
        }
        $o->extra = $i;
        $sum += staticRead(($i & 1) ? 'x' : 'y');
        if ($i === 3) { $name = 'scaleDown'; }
        $sum += $name($i & 3);
    }
    echo $sum, ' ', nextDefault(), "\n";
    $k = '01';
    $read = function () use ($o, $k): int { return $o->data[$k] ?? 0; };
    $list = [3, 4, 5];
    $add = function (int $i) use ($list): int { return ($list[$i & 3] ?? 2) + $i; };
    $k = '1';
    $list[0] = 55;
    $o->data['01'] = 77;
    echo $read(), ' ', $add(0), ' ', $add(3), "\n";
    $o->data['01'] = 'wrong';
    try { $read(); } catch (TypeError $e) { echo "type error\n"; }
}
?>
--EXPECT--
386 3
77 3 5
type error
