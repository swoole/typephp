--TEST--
Dynamic arithmetic captures preserve mixed values, overflow, references and operand snapshots
--FILE--
<?php
function capturedMap(array $input): array
{
    $out = [];
    foreach ($input as $value) { $out[] = $value * 3 + 1; }
    return $out;
}
function capturedOperators(mixed $left, mixed $right): array
{
    return [$left + $right, $left - $right, $left * $right, $left / $right,
        $left % $right, $left ** $right, $left < $right, $left >= $right];
}
function replaceCapturedInput(array &$input): int
{
    $input[0] = 99;
    return 2;
}
function capturedReferenceChecks(mixed $source): void
{
    $refs = [&$source, 5];
    $mapped = capturedMap($refs);
    $source = 99;
    var_dump($mapped === [13, 16]);
    $copy = $mapped;
    $mapped[] = 7;
    var_dump($copy === [13, 16]);
}
function main(): void
{
    $input = [0, 1, 2.5, '6', '2.5', true, false, null, PHP_INT_MAX, PHP_INT_MIN];
    $expected = [1, 4, 8.5, 19, 8.5, 4, 1, 1,
        (float) PHP_INT_MAX * 3.0 + 1.0, (float) PHP_INT_MIN * 3.0 + 1.0];
    $actual = capturedMap($input);
    foreach ($expected as $key => $value) { var_dump($actual[$key] === $value); }

    capturedReferenceChecks(4);
    var_dump(capturedOperators('7', 2) === [9, 5, 14, 3.5, 1, 49, false, true]);
    var_dump(capturedOperators(7.0, '2') === [9.0, 5.0, 14.0, 3.5, 1, 49.0, false, true]);

    $rows = [7];
    $answer = $rows[0] + replaceCapturedInput($rows);
    var_dump($answer === 9, $rows === [99]);
    $failed = false;
    try { capturedMap([[]]); }
    catch (TypeError $error) { $failed = true; }
    var_dump($failed);
    $failed = false;
    try { capturedMap([(object) ['id' => 1]]); }
    catch (TypeError $error) { $failed = true; }
    var_dump($failed);
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
