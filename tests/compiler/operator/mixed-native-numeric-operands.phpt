--TEST--
Mixed numeric RHS overloads preserve coercion, overflow, fallbacks and ordered value capture
--INI--
precision=17
serialize_precision=-1
--FILE--
<?php
function mixedNativeOperations(mixed $value, int $right): array {
    $out = [];
    try { $out[] = $value + $right; } catch (Throwable $error) { $out[] = get_class($error); }
    try { $out[] = $value - $right; } catch (Throwable $error) { $out[] = get_class($error); }
    try { $out[] = $value * $right; } catch (Throwable $error) { $out[] = get_class($error); }
    $out[] = $value < $right;
    $out[] = $value <= $right;
    $out[] = $value > $right;
    $out[] = $value >= $right;
    return $out;
}
function mixedFloatRelations(mixed $value, float $right): array {
    return [$value < $right, $value <= $right, $value > $right, $value >= $right];
}
function mixedNativeGreater(mixed $value, int $right): bool { return $value > $right; }
function replaceNumericSource(array &$values): int { $values[0] = 99; return 2; }
function main(): void {
    foreach ([11, -3, 0, 1.5, '12', '12.5', true, false, null, [], 'word', PHP_INT_MAX, PHP_INT_MIN] as $value) {
        echo json_encode(mixedNativeOperations($value, 3), JSON_PRESERVE_ZERO_FRACTION), "\n";
    }
    echo json_encode(mixedNativeOperations(PHP_INT_MAX, -1), JSON_PRESERVE_ZERO_FRACTION), "\n";
    echo json_encode(mixedNativeOperations(PHP_INT_MIN, -1), JSON_PRESERVE_ZERO_FRACTION), "\n";
    foreach ([3, 3.5, '3', false, null, []] as $value) {
        echo json_encode(mixedFloatRelations($value, 3.5)), "\n";
    }
    echo json_encode(mixedFloatRelations(NAN, 3.5)), "\n";
    echo json_encode(mixedFloatRelations(3, NAN)), "\n";
    foreach ([null, false, true] as $value) {
        foreach ([-3.0, -0.0, 0.0, 3.0, NAN, INF, -INF] as $right) {
            echo json_encode(mixedFloatRelations($value, $right)), "\n";
        }
        foreach ([-3, 0, 3] as $right) { echo json_encode(mixedNativeOperations($value, $right)), "\n"; }
    }
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        throw new RuntimeException('object-notice');
    });
    try { mixedFloatRelations(new stdClass(), 3.5); } catch (RuntimeException $error) { echo $error->getMessage(), "\n"; }
    try { mixedNativeGreater(new stdClass(), 3); } catch (RuntimeException $error) { echo $error->getMessage(), "\n"; }
    restore_error_handler();
    $values = [3];
    $result = $values[0] + replaceNumericSource($values);
    echo json_encode([$result, $values]), "\n";
    $values = [3];
    $reference =& $values[0];
    $result = $reference + replaceNumericSource($values);
    echo json_encode([$result, $values]), "\n";
}
?>
--EXPECT--
[14,8,33,false,false,true,true]
[0,-6,-9,true,true,false,false]
[3,-3,0,true,true,false,false]
[4.5,-1.5,4.5,true,true,false,false]
[15,9,36,false,false,true,true]
[15.5,9.5,37.5,false,false,true,true]
[4,-2,3,false,true,false,true]
[3,-3,0,true,true,false,false]
[3,-3,0,true,true,false,false]
["TypeError","TypeError","TypeError",false,false,true,true]
["TypeError","TypeError","TypeError",false,false,true,true]
[9.223372036854776e+18,9223372036854775804,2.7670116110564327e+19,false,false,true,true]
[-9223372036854775805,-9.223372036854776e+18,-2.7670116110564327e+19,true,true,false,false]
[9223372036854775806,9.223372036854776e+18,-9223372036854775807,false,false,true,true]
[-9.223372036854776e+18,-9223372036854775807,9.223372036854776e+18,true,true,false,false]
[true,true,false,false]
[false,true,false,true]
[true,true,false,false]
[true,true,false,false]
[true,true,false,false]
[false,false,true,true]
[false,false,false,false]
[false,false,false,false]
[true,true,false,false]
[false,true,false,true]
[false,true,false,true]
[true,true,false,false]
[true,true,false,false]
[true,true,false,false]
[true,true,false,false]
[-3,3,0,true,true,false,false]
[0,0,0,false,true,false,true]
[3,-3,0,true,true,false,false]
[true,true,false,false]
[false,true,false,true]
[false,true,false,true]
[true,true,false,false]
[true,true,false,false]
[true,true,false,false]
[true,true,false,false]
[-3,3,0,true,true,false,false]
[0,0,0,false,true,false,true]
[3,-3,0,true,true,false,false]
[false,true,false,true]
[false,false,true,true]
[false,false,true,true]
[false,true,false,true]
[false,true,false,true]
[false,true,false,true]
[false,true,false,true]
[-2,4,-3,false,true,false,true]
[1,1,0,false,false,true,true]
[4,-2,3,false,true,false,true]
object-notice
object-notice
[5,[99]]
[101,[99]]
