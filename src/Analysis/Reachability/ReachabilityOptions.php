<?php

namespace TypePhp\Analysis\Reachability;

final class ReachabilityOptions
{
    /** @var list<string>|null */
    private ?array $scope = null;
    /** @var list<string> */
    private array $keep = [];
    public bool $report = false;
    public bool $trustNative = false;

    public function __construct(mixed $rules, string $base)
    {
        if (!is_array($rules) || array_diff(array_keys($rules), ['scope', 'keep', 'report', 'trust-native']) !== []) {
            throw new \InvalidArgumentException('tree-shaking accepts only scope, keep, report and trust-native');
        }
        if (array_key_exists('report', $rules) && !is_bool($rules['report'])) {
            throw new \InvalidArgumentException('tree-shaking.report must be a boolean');
        }
        if (array_key_exists('trust-native', $rules) && !is_bool($rules['trust-native'])) {
            throw new \InvalidArgumentException('tree-shaking.trust-native must be a boolean');
        }
        $this->report = $rules['report'] ?? false;
        $this->trustNative = $rules['trust-native'] ?? false;
        if (array_key_exists('scope', $rules)) {
            $this->scope = $this->paths($rules['scope'], $base, 'scope');
        }
        if (array_key_exists('keep', $rules)) {
            $this->keep = $this->paths($rules['keep'], $base, 'keep');
        }
    }

    /** @return list<string> */
    private function paths(mixed $paths, string $base, string $key): array
    {
        if (!is_array($paths) || !array_is_list($paths)) {
            throw new \InvalidArgumentException("tree-shaking.{$key} must be a list of paths");
        }
        $resolved = [];
        foreach ($paths as $path) {
            if (!is_string($path) || trim($path) === '' || str_contains($path, "\0")) {
                throw new \InvalidArgumentException("Invalid tree-shaking.{$key} path");
            }
            $absolute = $path[0] === '/' || $path[0] === '\\' || preg_match('~^[a-z]:[/\\\\]~i', $path);
            $name = realpath($absolute ? $path : $base . '/' . $path);
            if ($name === false) {
                throw new \InvalidArgumentException("Unknown tree-shaking.{$key} path: {$path}");
            }
            $resolved[] = is_dir($name) ? rtrim($name, '/\\') . DIRECTORY_SEPARATOR : $name;
        }
        return $resolved;
    }

    /**
     * @param list<string> $files Canonical PHP inputs after ignore and alias filtering.
     * @return array<string, string>
     */
    public function roots(array $files): array
    {
        $roots = [];
        $unmatched = array_fill_keys($this->keep, true);
        foreach ($files as $file) {
            if ($this->scope !== null) {
                $roots[$file] = 'outside scope';
                foreach ($this->scope as $path) {
                    if ($this->matches($file, $path)) {
                        unset($roots[$file]);
                        break;
                    }
                }
            }
            foreach ($this->keep as $path) {
                if ($this->matches($file, $path)) {
                    $roots[$file] = 'keep';
                    unset($unmatched[$path]);
                }
            }
            if (str_ends_with($file, '.stub.php')) {
                $roots[$file] = 'stub';
            }
        }
        if ($unmatched !== []) {
            throw new \InvalidArgumentException('tree-shaking.keep matches no PHP source: ' . implode(', ', array_keys($unmatched)));
        }
        return $roots;
    }

    private function matches(string $file, string $path): bool
    {
        return str_ends_with($path, DIRECTORY_SEPARATOR) ? str_starts_with($file, $path) : $file === $path;
    }
}
