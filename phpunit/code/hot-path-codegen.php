<?php

function hotPathTrace(string $value): string
{
    return $value;
}

function hotPathArrayConcat(array $values, mixed $key, mixed $suffix, mixed $other): void
{
    $values['body'] .= $suffix;
    $values[$key] .= $suffix;
    $values['0'] .= $suffix;
    $result = ($values['body'] .= $suffix);
    $other['body'] .= $suffix;
}

function hotPathCodegen(int $limit): int
{
    $items = [];
    // Keep a runtime array read here; a literal [2] now folds to a constant.
    $other = [$limit];
    $value = 1;

    $items[0] = $value;
    $items[] = $value;
    $items[] = hotPathTrace('append');
    $appendResult = ($items[] = $value);
    $items[0] += $value;
    $items[0] += $other[0];
    $items[2] = $other[0];

    $assigned = ($items[1] = $value);
    $assigned += ($items[0] += $value);

    $safe = 'item-' . $limit;
    $ordered = hotPathTrace('left') . hotPathTrace('right');
    $length = strlen('item-' . $limit);

    while ($limit-- > 0) {
        ++$value;
    }

    return $assigned + $length + strlen($safe) + strlen($ordered) + $value;
}

function hotPathTypedReads(array $hash, string $str, bool $flag, int $fallback): void
{
    $hashValue = $hash['value'];
    $stringValue = $str[0];
    $arraySelection = $hash ?: null;
    $boolSelection = $flag ?: $fallback;

    // A compound left operand still needs the generic chain helper so the
    // array lookup is evaluated exactly once.
    $chainedSelection = $hash['value'] ?: $fallback;
}

function hotPathCounters(array $values, mixed $key, int $step): void
{
    $values[$key]++;
    ++$values[$key];
    --$values[0];
    $values[$key]--;
    $values[$key] += $step;
    $values['count'] -= 2;

    $previous = $values[$key]++;
    $current = ++$values[$key];
    $result = ($values[$key] += 1);
    $values[$step++]++;
    $values[$key] += hotPathTrace('3');
    $values[$key] *= $step;
}
