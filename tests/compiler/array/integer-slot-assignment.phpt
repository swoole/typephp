--TEST--
Direct array integer stores preserve keys, COW, references and typed property checks
--FILE--
<?php
declare(strict_types=1);
function writeIntegerSlots(array $values, int $index, string $key, int $value): array {
    $values[$index] = $value;
    $values[$key] = $value;
    return $values;
}
final class IntegerStoreHolder {
    public int $number = 3;
    public float $amount = 1.5;
    public string $text = 'keep';
}
function main(): void {
    $source = [1, 2];
    $copy = writeIntegerSlots($source, -2, '01', 9);
    echo json_encode([$source, $copy]), "\n";
    $numeric = writeIntegerSlots([], 2, '2', 7);
    $numeric[] = 8;
    echo json_encode($numeric), "\n";
    $binary = writeIntegerSlots([], 0, "a\0b", 11);
    echo $binary["a\0b"], ':', count($binary), "\n";
    $source = ['slot' => 1];
    $reference =& $source['slot'];
    $copy = writeIntegerSlots($source, 0, 'slot', 19);
    echo json_encode([$source, $copy, $reference]), "\n";
    $holder = new IntegerStoreHolder();
    $values = [];
    $values['number'] =& $holder->number;
    $values['amount'] =& $holder->amount;
    $values['text'] =& $holder->text;
    $values['number'] = 23;
    $values['amount'] = 29;
    try { $values['text'] = 31; } catch (TypeError $error) { echo "typed TypeError\n"; }
    echo json_encode([$holder->number, $holder->amount, $holder->text, is_float($values['amount'])]), "\n";
    unset($values);
    $values['new'] = 37;
    echo json_encode($values), "\n";
}
?>
--EXPECT--
[[1,2],{"0":1,"1":2,"-2":9,"01":9}]
{"2":7,"3":8}
11:2
[{"slot":19},{"slot":19,"0":19},19]
typed TypeError
[23,29,"keep",true]
{"new":37}
