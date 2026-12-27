--TEST--
Literal match dispatch in loops preserves strict identity, lazy arms, warnings and fallback reads
--FILE--
<?php
declare(strict_types=1);

final class MatchRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "unexpected isset "; return false; }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'bad') {
            throw new RuntimeException('unselected arm');
        }
        return match ($key) {
            'kind' => 'sale',
            'qty' => 3,
            'price' => 5,
            'meta' => ['kind' => 'sale'],
            default => null,
        };
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function classify(array $values): void
{
    foreach ($values as $value) {
        echo match ($value) {
            default => 'other',
            0 => 'int',
            '0' => 'string',
            null => 'null',
            true, false => 'bool',
            "a\0b", 'x' => 'bytes',
            0, 'x', 'last' => 'last',
        }, '|';
    }
    echo "\n";
}

function totals(array $rows): void
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += match ($row['kind']) {
            'sale', 'offer' => $row['qty'] * $row['price'],
            'skip' => 0,
            default => $row['bad'],
        };
        $sum += match ($row['kind']) { default => 0, 'sale' => 2 } + $row['price'];
        $sum += $row['qty'] * match ($row['kind']) { 'sale' => 2, default => 1 };
        $sum += match ($row['meta']['kind']) { 'sale' => 2, default => 1 };
        echo $sum, "\n";
    }
}

function label(): int { echo "label "; return 3; }
function arm(): int { echo "arm "; return 7; }

function effects(array $rows): void
{
    foreach ($rows as $row) {
        echo match ($row['kind']) { 0 => arm(), default => 2 }, ' ';
        echo match ($row['kind']) { 0 => 1, label() => 2, default => 3 }, ' ';
        try {
            echo match ($row['kind']) { 0 => 4, 3 => 6 };
        } catch (UnhandledMatchError $e) {
            echo 'unhandled';
        }
        echo "\n";
    }
}

function missing(array $rows): void
{
    foreach ($rows as $row) {
        echo match ($row['kind']) { null => 'null', false => 'false', default => 'other' }, "\n";
    }
}

function boundaries(array $rows): void
{
    foreach ($rows as $row) {
        try {
            echo intdiv(match ($row['kind']) { 0 => $row['qty'] + 1, 1 => 8 }, 2);
        } catch (TypeError $e) {
            echo 'overflow';
        } catch (UnhandledMatchError $e) {
            echo 'unhandled';
        }
        echo "\n";
    }
}

function referenceTotals(mixed $kind): void
{
    totals([['kind' => &$kind, 'qty' => 3, 'price' => 5, 'meta' => ['kind' => &$kind]],
        ['kind' => 'offer', 'qty' => '2', 'price' => 4, 'meta' => ['kind' => 'other']], new MatchRow()]);
}

function main(): void
{
    classify([0, '0', 0.0, false, true, null, "a\0b", 'a', 'x', 'last', [], new stdClass()]);
    referenceTotals('sale');
    boundaries([['kind' => 0, 'qty' => PHP_INT_MAX], ['kind' => 1, 'qty' => PHP_INT_MAX], ['kind' => 2]]);
    effects([['kind' => 0], ['kind' => 3], ['kind' => '0']]);
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    missing([[], ['kind' => null], ['kind' => false]]);
    restore_error_handler();
}
?>
--EXPECT--
int|string|other|bool|bool|null|bytes|other|bytes|last|other|other|
30
45
get(kind) get(qty) get(price) get(kind) get(price) get(qty) get(kind) get(meta) 75
overflow
4
unhandled
arm 7 1 4
2 label 2 6
2 label 3 unhandled
Undefined array key "kind"
null
null
false
