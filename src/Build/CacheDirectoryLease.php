<?php

namespace TypePhp\Build;

/** Keeps cache pruning separate from builders that still consume cached paths. */
final class CacheDirectoryLease
{
    /** @var resource */
    private $handle;

    private function __construct($handle)
    {
        $this->handle = $handle;
    }

    public static function acquire(string $file, int $operation): ?self
    {
        $handle = fopen($file, 'c+');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open cache lock: ' . $file);
        }
        if (!flock($handle, $operation)) {
            fclose($handle);
            return null;
        }
        return new self($handle);
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }
}
