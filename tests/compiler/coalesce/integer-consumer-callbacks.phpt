--TEST--
Integer coalesce snapshots survive cast warnings, source mutation and throwing handlers
--FILE--
<?php
class CoalesceCastProbe {
    public function __destruct() { echo "destroy\n"; }
}
function castProbeQuery(array $values): int { return (int)($values['score'] ?? 7); }
function prepareCastProbe(): array {
    $GLOBALS['coalesce_cast_source'] = ['slot' => new CoalesceCastProbe()];
    return ['score' => &$GLOBALS['coalesce_cast_source']['slot']];
}
function castProbeKey(): string { echo "key\n"; return 'result'; }
function storeCastProbe(array $values): void {
    $target = [];
    $target[castProbeKey()] = (int)($values['score'] ?? 7);
    echo 'stored:', $target['result'], "\n";
}
function main(): void {
    $values = prepareCastProbe();
    set_error_handler(function(int $severity, string $message, string $file, int $line): bool {
        echo "handler:start\n";
        $GLOBALS['coalesce_cast_source']['slot'] = null;
        echo "handler:end\n";
        return true;
    });
    $result = castProbeQuery($values);
    restore_error_handler();
    echo 'value:', $result, "\n";
    $values = prepareCastProbe();
    set_error_handler(function(int $severity, string $message, string $file, int $line): bool {
        echo "throwing\n";
        $GLOBALS['coalesce_cast_source']['slot'] = null;
        throw new RuntimeException('cast failed');
    });
    try { castProbeQuery($values); } catch (RuntimeException $error) { echo "caught\n"; }
    restore_error_handler();
    $values = prepareCastProbe();
    set_error_handler(function(int $severity, string $message, string $file, int $line): bool {
        echo "store:handler\n";
        $GLOBALS['coalesce_cast_source']['slot'] = null;
        return true;
    });
    storeCastProbe($values);
    restore_error_handler();
}
?>
--EXPECT--
handler:start
handler:end
destroy
value:1
throwing
destroy
caught
key
store:handler
destroy
stored:1
