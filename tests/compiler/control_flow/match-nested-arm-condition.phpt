--TEST--
Nested match arm conditions preserve subject evaluation, laziness and exceptions
--FILE--
<?php
function mark(array &$events, string $name, int $value): int
{
    $events[] = $name;
    return $value;
}

function forbidden(): int
{
    throw new RuntimeException('A skipped match condition was evaluated');
}

function subjectValue(int $value): int
{
    return $value;
}

function main(): void
{
    $events = [];
    $result = match (mark($events, 'outer', 2)) {
        match (mark($events, 'first', 10)) {
            10 => mark($events, 'first-arm', 1),
        } => 'wrong',
        match (mark($events, 'second', 20)) {
            20 => match (mark($events, 'deep', 30)) {
                30 => mark($events, 'deep-arm', 2),
            },
        }, match (forbidden()) { default => 2 } => 'nested',
        match (forbidden()) { default => 2 } => 'wrong',
        default => 'wrong',
    };
    echo json_encode([$result, $events]), "\n";

    $subject = 1;
    $result = match ($subject) {
        match ($subject = 2) { 2 => 2 } => 'changed',
        default => 'original',
    };
    echo 'variable=', $result, ':', $subject, "\n";

    $subject = 1;
    $result = match (subjectValue($subject)) {
        match ($subject = 2) { 2 => 2 } => 'changed',
        default => 'original',
    };
    echo 'snapshot=', $result, ':', $subject, "\n";

    $array = [1];
    $result = match ($array[0]) {
        match ($array[0] = 2) { 2 => 2 } => 'changed',
        default => 'original',
    };
    echo 'array=', $result, ':', $array[0], "\n";

    $inner = 1;
    $result = match (8) {
        match ($inner) { ($inner = 2) => 8, default => 7 } => 'changed',
        8 => 'fallback',
    };
    echo 'inner=', $result, ':', $inner, "\n";

    $result = match (2) {
        match (true) { true => '2' } => 'string',
        2 => 'integer',
    };
    echo 'strict=', $result, "\n";

    $index = 0;
    $result = match ($index++) {
        match ($index++) { 1 => 0, default => 9 } => 'matched',
        default => 'default',
    };
    echo 'post=', $result, ':', $index, "\n";

    try {
        $result = match (1) {
            match (9) { 1 => 1 } => 'wrong',
            default => 'wrong',
        };
        echo $result, "\n";
    } catch (UnhandledMatchError $error) {
        echo "unhandled\n";
    }
}
?>
--EXPECT--
["nested",["outer","first","first-arm","second","deep","deep-arm"]]
variable=changed:2
snapshot=original:2
array=original:2
inner=changed:2
strict=integer
post=matched:2
unhandled
