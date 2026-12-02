<?php

/** @return list<string> */
function opcodeBenchmarkFiles(string $root, ?string $manifest = null): array
{
    if ($manifest !== null) {
        $paths = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($paths) || !array_is_list($paths) || $paths === []) {
            throw new RuntimeException('Expected a nonempty JSON list of PHP source paths');
        }
        $files = [];
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '') {
                throw new RuntimeException('Benchmark input paths must be nonempty strings');
            }
            $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\\\')
                || (strlen($path) > 2 && $path[1] === ':' && in_array($path[2], ['/', '\\'], true));
            $file = $absolute ? $path : $root . '/' . $path;
            if (!is_file($file)) {
                throw new RuntimeException('Missing benchmark input: ' . $file);
            }
            $files[] = $file;
        }
        return $files;
    }

    // Stable sampling of the installed vendor tree; no generated inventory is
    // required in Git. An explicit manifest can pin a historical input set.
    $vendor = $root . '/vendor';
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($vendor, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
    sort($files, SORT_STRING);
    $total = count($files);
    if ($total === 0) {
        throw new RuntimeException('No vendor PHP sources found: ' . $vendor);
    }
    $count = min(384, $total);
    $sample = [];
    for ($index = 0; $index < $count; ++$index) {
        $sample[] = $files[intdiv($index * $total, $count)];
    }
    return $sample;
}
