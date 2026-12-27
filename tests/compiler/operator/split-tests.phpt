--TEST--
Split predicates distinguish absent, empty, zero and binary tokens with positive and negative limits
--FILE--
<?php
declare(strict_types=1);

class SplitInput implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "has "; return true; }
    public function offsetGet(mixed $key): mixed { echo "get "; return 'user:id:0'; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function inspectParts(array $values): void
{
    foreach ($values as $value) {
        if (explode(':', $value)[0] === 'user') { echo 'u'; }
        if (explode(':', $value, 0)[0] === 'user:id') { echo 'z'; }
        if ((explode(':', $value, 1)[1] ?? 'a') === 'a') { echo 'a'; }
        if (isset(explode(':', $value)[1])) { echo 'i'; }
        if (empty(explode(':', $value)[1])) { echo 'e'; }
        if (!empty(explode(':', $value, 2)[1])) { echo 't'; }
        if ((explode(':', $value, 2)[1] ?? '') === 'id:0') { echo 'r'; }
        if ((explode(':', $value)[1] ?? null) !== null) { echo 'p'; }
        if ((explode(':', $value)[1] ?? '') === '0') { echo '0'; }
        if ((explode(':', $value)[2] ?? '') === '') { echo 'b'; }
        if ('user' === (explode(':', $value, -1)[0] ?? 'x')) { echo 'n'; }
        if (isset(explode(':', $value, -2)[1])) { echo 's'; }
        if ((explode('::', $value, -1)[1] ?? '') === 'x') { echo 'x'; }
        if ((explode("\0", $value)[1] ?? '') === "\xff") { echo 'f'; }
        if ((explode(':', $value)[0] ?? '') === "x\0y") { echo 'y'; }
        echo ".\n";
    }
}

function inspectRows(array $rows): void
{
    foreach ($rows as $row) {
        if (explode(':', $row['v'] ?? 'user', 2)[0] === 'user') { echo 'u'; }
        if ((explode(':', $row['v'] ?? '')[1] ?? null) === 'id') { echo 'i'; }
        echo ".\n";
    }
}

function inspectReference(mixed $text): void
{
    $rows = [['v' => &$text]];
    inspectRows($rows);
    $text = 'guest:0';
    inspectRows($rows);
}

function main(): void
{
    inspectParts(['', '0', ':', 'user', 'user:id', 'user:id:0', 'user:0', 'a::x::b', 'a:b:c:d', ':::', "x\0y", "z\0\xff"]);
    inspectRows([[], ['v' => null], ['v' => 'user:id'], new SplitInput()]);
    inspectReference('user:id');
    foreach ([['bad']] as $value) {
        try {
            if (isset(explode(':', $value)[1])) { echo 'unexpected'; }
        } catch (TypeError $e) { echo "type\n"; }
    }
    foreach (['abc'] as $value) {
        try {
            if (empty(explode('', $value)[0])) { echo 'unexpected'; }
        } catch (ValueError $e) { echo "separator\n"; }
    }
}
?>
--EXPECT--
aeb.
aeb.
aiepb.
uaeb.
uzaitpbn.
uaitrpn.
uaiep0bn.
aietpsx.
aitps.
aietpbs.
aeby.
aebf.
u.
u.
ui.
has get uhas get i.
ui.
.
type
separator
