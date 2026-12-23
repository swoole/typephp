--TEST--
Backed enum lookups preserve nullable fields, case identity and conditional case counts
--FILE--
<?php
enum Signal: int {
    case Off = 0;
    case On = 2;
    public const DEFAULT_SIGNAL = self::Off;
}
enum Label: string {
    case EmptyLabel = '';
}
enum Direction {
    case North;
    case South;
    case East;
}
function selectCases(bool $which): bool {
    echo "select\n";
    return $which;
}
function checkSignal(int $number): void {
    $found = Signal::tryFrom($number);
    var_dump($found === Signal::Off);
    var_dump(Signal::tryFrom($number)?->name);
    var_dump(Signal::tryFrom($number)?->value);
    var_dump(null !== Signal::tryFrom($number)?->name);
}
function main(): void {
    checkSignal(0);
    checkSignal(1);
    var_dump(Label::tryFrom('')?->value === null);
    var_dump(Label::tryFrom('x')?->value === null);
    echo count(Signal::cases()), "\n";
    echo count(selectCases(true) ? Direction::cases() : Label::cases()), "\n";
    echo count(selectCases(false) ? Direction::cases() : Label::cases()), "\n";
    try { Signal::from(1); } catch (ValueError $e) { echo "invalid\n"; }
}
?>
--EXPECT--
bool(true)
string(3) "Off"
int(0)
bool(true)
bool(false)
NULL
NULL
bool(false)
bool(false)
bool(true)
2
select
3
select
1
invalid
