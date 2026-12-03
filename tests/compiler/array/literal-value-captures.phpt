--TEST--
Runtime string-key literal captures preserve values, ordering, references and ownership
--FILE--
<?php
function literalCapturedRecord(mixed $value): array { return ['slot' => $value, 'flag' => false, 'tail' => null]; }
function literalTemporaryNames(mixed $tmp_var_0, mixed $tmp_var_1): array
{
    return ['first' => $tmp_var_0, 'second' => $tmp_var_1];
}
function literalReplaceSource(array &$source): int { $source = ['slot' => 'after']; return 9; }
function literalSourceOrder(array $source): array
{
    return ['before' => $source['slot'], 'after' => literalReplaceSource($source)];
}
function literalReplaceProperty(object $source): int { $source->value = 'after'; return 9; }
function literalPropertyOrder(object $source): array
{
    return ['before' => $source->value, 'after' => literalReplaceProperty($source)];
}
function literalReferenceChecks(mixed $source): void
{
    $row = ['snapshot' => $source, 'other' => 1];
    $reference = ['kept' => &$source];
    $source = 'after';
    var_dump($row['snapshot'] === 'before', $reference['kept'] === 'after');
}
function literalTrace(array &$events, string $event, int $value): int { $events[] = $event; return $value; }
class LiteralCaptureLifetime
{
    public static int $drops = 0;
    public function __destruct() { self::$drops++; }
}
function literalCapturedObject(): array { return ['value' => new LiteralCaptureLifetime(), 'other' => 1]; }
function literalThrowValue(): int { throw new RuntimeException('later value'); }
function literalFailedEntries(): array
{
    return ['value' => new LiteralCaptureLifetime(), 'later' => literalThrowValue()];
}
function main(): void
{
    $ok = true;
    foreach ([null, false, true, 42, 2.5, "bytes\0data", [1, 2], new stdClass()] as $value) {
        $row = literalCapturedRecord($value);
        if ($row['slot'] !== $value || $row['flag'] !== false || $row['tail'] !== null) { $ok = false; }
    }
    var_dump($ok);
    var_dump(literalTemporaryNames('one', 'two') === ['first' => 'one', 'second' => 'two']);
    $source = [1, 2];
    $row = literalCapturedRecord($source);
    $row['slot'][] = 3;
    var_dump($source === [1, 2], $row['slot'] === [1, 2, 3]);
    var_dump(literalSourceOrder(['slot' => 'before']) === ['before' => 'before', 'after' => 9]);
    $holder = new stdClass();
    $holder->value = 'before';
    var_dump(literalPropertyOrder($holder) === ['before' => 'before', 'after' => 9], $holder->value === 'after');
    literalReferenceChecks('before');
    $value = 7;
    $keys = ['0' => $value, '01' => $value, '-1' => $value, '' => $value, "key\0tail" => $value];
    var_dump(array_keys($keys) === [0, '01', -1, '', "key\0tail"]);
    $events = [];
    $duplicate = ['same' => literalTrace($events, 'first', 1), 'same' => literalTrace($events, 'second', 2)];
    var_dump($duplicate === ['same' => 2], $events === ['first', 'second']);
    $row = literalCapturedObject();
    var_dump($row['value'] instanceof LiteralCaptureLifetime, LiteralCaptureLifetime::$drops === 0);
    unset($row);
    var_dump(LiteralCaptureLifetime::$drops === 1);
    $failed = false;
    try { literalFailedEntries(); }
    catch (RuntimeException $error) { $failed = $error->getMessage() === 'later value'; }
    var_dump($failed, LiteralCaptureLifetime::$drops === 2);
    $row = literalCapturedRecord(fopen('php://memory', 'r+'));
    var_dump(is_resource($row['slot']));
    fclose($row['slot']);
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
