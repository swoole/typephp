<?php
declare(strict_types=1);

function decodeResult(string $decode, string $json, bool $assoc, int $depth, int $flags): array
{
    json_decode('{');
    try {
        $result = $decode($json, $assoc, $depth, $flags);
        return ['ok', serialize($result), json_last_error(), json_last_error_msg()];
    } catch (JsonException $e) {
        return ['error', $e->getCode(), $e->getMessage(), json_last_error(), json_last_error_msg()];
    }
}

function checkDecode(string $json, bool $assoc, int $depth, int $flags): void
{
    $expected = decodeResult('json_decode', $json, $assoc, $depth, $flags);
    $actual = decodeResult('tp_phpx', $json, $assoc, $depth, $flags);
    if ($actual !== $expected) {
        throw new RuntimeException("assoc=$assoc flags=$flags depth=$depth input=" . bin2hex(substr($json, 0, 100))
            . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

function samples(): Generator
{
    yield from [
        '', '""', '"a"', '"abc', 'true', 'null', '0', '-0.0', '1e999', '18446744073709551617',
        "\xef\xbb\xbf{}", "[]\0", '[-9223372036854775808,9223372036854775807]',
        '[{"a":1,"b":9223372036854775808}]', '[5e-324,1.7976931348623157e308]',
        '{"0":null,"-1":1,"00":2,"0":3}', '{"\u0000key":1}', '{"a":{"b":[0]}}',
        '{"":{"a\u0000b":1},"0":"x","-2":{},"0":[{}]}', '[{"x":{}},{"\u0000":null}]',
        '{"a":null} extra', "[\n\"中文\", \n false,]", '["\uD83D\uDE00","\u0000"]',
    ];
    foreach (range(0, 65) as $length) {
        $prefix = str_repeat('x', $length);
        yield '"' . $prefix;
        yield '"' . $prefix . '"';
        yield '{"' . $prefix . '":1,"next":null}';
        foreach (['\\n', '\\"', '\\\\', '\u00ff', '\uD83D\uDE00', '\uD800', '\uDC00', '\u123', '\\q',
                  "\0", "\x1f", "\x7f", "\x80", "\xc0\xaf", "\xed\xa0\x80", "\xf4\x90\x80\x80", '中文', '🙂'] as $event) {
            yield "[\n\"" . $prefix . $event . str_repeat('y', 33) . '"]';
            yield '"' . $prefix . $event;
        }
    }
}

function workloads(array $files): Generator
{
    $short = ['id' => 123, 'ok' => true, 'name' => 'alice', 'tags' => ['red', 'blue']];
    $row = $short + ['url' => 'https://www.example.com/product/23456', 'title' => str_repeat('Item ', 12)];
    $encode = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
    foreach ([
        'short' => $short,
        'short-rows' => array_fill(0, 256, $short),
        'api-rows' => array_fill(0, 256, $row),
        'integers' => range(1, 4096),
        'chinese' => ['text' => str_repeat('中文内容', 512)],
        'escaped' => ['text' => str_repeat("ab\ncd\"ef\\", 512)],
        'sparse-escapes' => ['text' => str_repeat(str_repeat('x', 127) . "\n", 64)],
        'ascii-256' => ['text' => str_repeat('a', 256)],
        'ascii-8192' => ['text' => str_repeat('a', 8192)],
    ] as $name => $value) {
        yield $name => [json_encode($value, $encode), JSON_OBJECT_AS_ARRAY];
    }
    yield 'api-objects' => [json_encode(array_fill(0, 256, $row), $encode), 0];
    yield 'composer.lock' => [file_get_contents(dirname(__DIR__, 2) . '/composer.lock'), JSON_OBJECT_AS_ARRAY];
    foreach ($files as $file) {
        $json = file_get_contents($file);
        yield basename($file) => [$json, JSON_OBJECT_AS_ARRAY | JSON_THROW_ON_ERROR];
        yield basename($file) . '-objects' => [$json, JSON_THROW_ON_ERROR];
    }
}

function cpuNanoseconds(): int
{
    $usage = getrusage();
    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000_000
        + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) * 1_000;
}

function measure(string $decode, string $json, bool $assoc, int $flags, int $count): float
{
    $start = cpuNanoseconds();
    for ($i = 0; $i < $count; ++$i) {
        $decode($json, $assoc, 512, $flags);
    }
    return (cpuNanoseconds() - $start) / $count;
}

$files = array_slice($argv, 1);
$verify = ($files[0] ?? null) === '--verify';
if ($verify) {
    array_shift($files);
}
$cases = 0;
foreach (samples() as $json) {
    foreach ([false, true] as $assoc) {
        foreach ([0, JSON_BIGINT_AS_STRING, JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE] as $flags) {
            foreach ([0, JSON_THROW_ON_ERROR] as $throw) {
                checkDecode($json, $assoc, 512, $flags | $throw);
                ++$cases;
            }
        }
    }
}
foreach ([1, 2, 3, 4] as $depth) {
    foreach ([false, true] as $assoc) {
        checkDecode('{"a":{"b":[0]}}', $assoc, $depth, 0);
        ++$cases;
    }
}
// Exercise the exact-length input reader around both the cache boundary and
// the former 2 MiB cutoff, including truncated tokens at the end of the span.
foreach ([262143, 262144, 262145, 2097152, 2097153] as $length) {
    foreach (['[123.5,true,null]', '{"x":"\ud83d\ude00"}', '[1e', '"\u123', '{"x":false', '[{},9223372036854775808]'] as $suffix) {
        $input = str_repeat(' ', $length - strlen($suffix)) . $suffix;
        foreach ([false, true] as $assoc) {
            checkDecode($input, $assoc, 512, JSON_THROW_ON_ERROR);
            ++$cases;
        }
    }
}
unset($input);
echo "$cases correctness cases passed\n";
if (!$verify) {
    echo "case,bytes,fast_path,zend_cpu_ns,phpx_cpu_ns,speedup\n";
}
foreach (workloads($files) as $name => [$json, $flags]) {
    $assoc = (bool) ($flags & JSON_OBJECT_AS_ARRAY);
    $flags &= ~JSON_OBJECT_AS_ARRAY;
    json_decode($json, $assoc, 512, $flags | JSON_THROW_ON_ERROR);
    checkDecode($json, $assoc, 512, $flags);
    $hit = tp_fast_path($json, $assoc);
    if ($verify) {
        echo $name, $hit ? " fast\n" : " fallback\n";
        continue;
    }
    $count = 1;
    while (measure('json_decode', $json, $assoc, $flags, $count) * $count < 4e6) {
        $count *= 2;
    }
    $times = [];
    for ($round = 0; $round <= 12; ++$round) {
        foreach ($round % 2 ? ['json_decode', 'tp_phpx'] : ['tp_phpx', 'json_decode'] as $decode) {
            $ns = measure($decode, $json, $assoc, $flags, $count);
            if ($round) {
                $times[$decode][] = $ns;
            }
        }
    }
    foreach ($times as $decode => $values) {
        sort($values);
        $median[$decode] = ($values[5] + $values[6]) / 2;
    }
    printf("%s,%d,%d,%.1f,%.1f,%.3f\n", $name, strlen($json), $hit, $median['json_decode'],
        $median['tp_phpx'], $median['json_decode'] / $median['tp_phpx']);
}
