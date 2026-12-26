<?php

// Usage: php verify.php path/to/full/gui_demo path/to/pruned/gui_demo [...]
if ($argc < 3) {
    fwrite(STDERR, "Expected at least two GUI executables.\n");
    exit(1);
}

function capture(array $command): string
{
    $errors = tmpfile();
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => $errors], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start ' . $command[0]);
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    rewind($errors);
    $stderr = stream_get_contents($errors);
    fclose($errors);
    if ($status !== 0 || $stderr !== '' || $output === false) {
        throw new RuntimeException("{$command[0]} exited with status {$status}\n{$stderr}");
    }
    return $output;
}

$cases = [
    'default' => [],
    'empty' => [''],
    'increment' => ['++-+++'],
    'negative' => ['---'],
    'reset' => ['++R--+'],
    'unknown input' => ['?+-zR+'],
    'long sequence' => [str_repeat('++-R-++', 25)],
];
$executables = array_slice($argv, 1);
foreach ($cases as $case => $arguments) {
    $reference = capture([PHP_BINARY, __DIR__ . '/reference.php', ...$arguments]);
    foreach ($executables as $executable) {
        $actual = capture([$executable, ...$arguments]);
        if ($actual !== $reference) {
            throw new RuntimeException("{$executable} failed {$case}\nExpected:\n{$reference}\nActual:\n{$actual}");
        }
    }
    echo $case, ' OK (', strlen($reference), " bytes)\n";
}
printf("%d output comparisons passed.\n", count($executables) * count($cases));
