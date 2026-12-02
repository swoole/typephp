<?php

// Generate a fresh input manifest for the hotpath scanners. Reports containing
// source_sha256 use the same format and can still be passed to the scanners.
if ($argc < 3) {
    fwrite(STDERR, "Usage: php create-source-manifest.php OUTPUT.json LABEL=SOURCE [LABEL=SOURCE ...]\n");
    exit(2);
}
$manifest = [];
foreach (array_slice($argv, 2) as $argument) {
    $parts = explode('=', $argument, 2);
    if (count($parts) !== 2 || $parts[0] === '' || !file_exists($parts[1])) {
        throw new RuntimeException('Expected LABEL=SOURCE with an existing source path: ' . $argument);
    }
    [$label, $path] = $parts;
    if (isset($manifest[$label])) {
        throw new RuntimeException('Duplicate source label: ' . $label);
    }
    $files = [];
    if (is_file($path)) {
        $files[] = realpath($path);
    } else {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getRealPath();
            }
        }
    }
    sort($files, SORT_STRING);
    $hashes = [];
    foreach ($files as $file) {
        $hash = hash_file('sha256', $file);
        if ($hash === false) {
            throw new RuntimeException('Cannot hash PHP source: ' . $file);
        }
        $hashes[$file] = $hash;
    }
    $manifest[$label] = ['source_sha256' => $hashes];
}
if (file_put_contents($argv[1], json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
    throw new RuntimeException('Cannot write source manifest: ' . $argv[1]);
}
