<?php

namespace TypePhp\Analysis\Reachability;

use TypePhp\Build\AstCache;
use TypePhp\Build\AtomicFile;

/** Only unresolved names are cached. Providers are rebound on every invocation. */
final class ReachabilityCache
{
    private FileDependencyCollector $collector;

    public function __construct(
        private AstCache $ast,
        private string $directory,
        private string $fingerprint,
        private bool $force,
    ) {
        $this->collector = new FileDependencyCollector();
    }

    public function summarize(string $file): array
    {
        $source = file_get_contents($file);
        if ($source === false || $source === '' || !mb_check_encoding($source, 'UTF-8')) {
            throw new \UnexpectedValueException('unreadable or invalid PHP input');
        }
        $path = $this->directory . '/' . hash('sha256', $file) . '.json';
        $key = hash('sha256', $this->fingerprint . "\0" . AstCache::PARSER_VERSION . "\0" . $source);
        if (!$this->force && is_file($path)) {
            $entry = json_decode((string) @file_get_contents($path), true);
            if (is_array($entry) && is_array($entry['summary'] ?? null)
                && ($entry['checksum'] ?? null) === hash('sha256', $key . serialize($entry['summary']))) {
                return $entry['summary'];
            }
        }

        $summary = $this->collector->collect($this->ast->load($file, $source));
        try {
            AtomicFile::write($path, json_encode([
                'summary' => $summary,
                'checksum' => hash('sha256', $key . serialize($summary)),
            ], JSON_THROW_ON_ERROR));
        } catch (\JsonException | \RuntimeException) {
            // As with AstCache, failure to persist a valid result is not a compilation error.
        }
        return $summary;
    }
}
