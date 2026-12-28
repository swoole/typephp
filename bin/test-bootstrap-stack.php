#!/usr/bin/env php
<?php

// Regress native compiler stack exhaustion on long chains of conditional flags.
$root = dirname(__DIR__);
$options = getopt('', ['compiler:']);
$compiler = realpath($options['compiler'] ?? $root . (PHP_OS_FAMILY === 'Windows' ? '/tpc.exe' : '/tpc'));
if ($compiler === false || !is_executable($compiler)) {
    throw new RuntimeException('A built compiler is required');
}

if (PHP_OS_FAMILY === 'Windows') {
    $file = fopen($compiler, 'rb');
    fseek($file, 0x3c);
    $pe = unpack('V', fread($file, 4))[1];
    fseek($file, $pe);
    if (fread($file, 4) !== "PE\0\0") {
        throw new RuntimeException('Invalid compiler PE signature');
    }
    // The optional header follows the PE signature and the 20-byte COFF header.
    $optional = $pe + 24;
    fseek($file, $optional);
    $format = match (unpack('v', fread($file, 2))[1]) {
        0x10b => 'V', // PE32
        0x20b => 'P', // PE32+
    };
    fseek($file, $optional + 72);
    $reserve = unpack($format, fread($file, 8))[1];
    fclose($file);
    if ($reserve !== 32 * 1024 * 1024) {
        throw new RuntimeException("Unexpected compiler stack reserve of $reserve bytes");
    }
}

$dir = $root . '/build/bootstrap-stack-' . PHP_VERSION;
if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
    throw new RuntimeException('Cannot create stack regression directory');
}
$code = "<?php\nclass Flags {\n";
$terms = [];
for ($i = 0; $i < 128; $i++) {
    $code .= "    public bool \$flag$i = false;\n";
    $code .= "    public const MASK$i = " . (1 << ($i % 24)) . ";\n";
    $terms[] = "(\$this->flag$i ? self::MASK$i : 0)";
}
foreach ([64, 128] as $count) {
    $chain = implode(" |\n            ", array_slice($terms, 0, $count));
    $code .= "    public function bits$count(): int {\n        \$bits = $chain;\n        return \$bits;\n    }\n";
}
$code .= "}\nfunction main(): void { \$f = new Flags(); echo \$f->bits64(), \$f->bits128(); }\n";
$source = $dir . '/Flags.php';
file_put_contents($source, $code);
$command = [
    $compiler, $source, '--force', '--dry', '--optimize=2', '--no-progress',
    '--job', getenv('PHP_COMPILER_JOBS') ?: '1', '--build-dir', $dir . '/build', '--output', $dir . '/flags',
];
$process = proc_open($command, [], $pipes, $root);
if (!is_resource($process) || proc_close($process) !== 0) {
    throw new RuntimeException('Native compiler failed to translate long binary expressions');
}
if (!is_file($dir . '/build/Flags.cc')) {
    throw new RuntimeException('Expected C++ source for Flags.php');
}
