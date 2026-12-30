--TEST--
Native enum cases bind as same-type vectors across scopes, selections, calls and unset
--FILE--
<?php
#[Native]
enum Mode: int {
    case First = 12;
    case Second = -1;
}

#[Native]
function modes(bool $all): std::vector<Mode> {
    return $all ? Mode::cases() : std::vector<Mode>([Mode::Second]);
}

function show(std::vector<Mode> $values): void {
    foreach ($values as $mode) { echo $mode->value, ' '; }
    echo count($values), "\n";
}

function check(bool $bind): void {
    if ($bind) { $m = Mode::cases(); }
    var_dump(isset($m));
    $m = std::vector<Mode>([Mode::First]);
    show($m);
    for ($i = 0; $i < 2; $i++) {
        $m = Mode::cases();
        show($m);
        unset($m);
        var_dump(isset($m), empty($m));
    }
    $m = match ($bind) { true => modes(false), default => Mode::cases() };
    show($m);
}

function main(): void {
    $v = Mode::cases();
    unset($v);
    var_dump(isset($v));
    show(Mode::cases());
    check(false);
    check(true);
}
?>
--EXPECT--
bool(false)
12 -1 2
bool(false)
12 1
12 -1 2
bool(false)
bool(true)
12 -1 2
bool(false)
bool(true)
12 -1 2
bool(true)
12 1
12 -1 2
bool(false)
bool(true)
12 -1 2
bool(false)
bool(true)
-1 1
