<?php

namespace TypePhp\Analysis\Reachability;

use TypePhp\Build\AtomicFile;

final class ReachabilityResult
{
    /** @var array<string, string> */
    private array $excluded = [];
    private array $report;
    private string $fingerprint;

    /**
     * @param list<string> $files
     * @param array<string, string> $providers
     */
    public function __construct(
        public array $files,
        array $providers,
        array $roots,
        array $retained,
        array $pruned,
        string $fallback,
        float $started,
    ) {
        $removed = array_fill_keys($pruned, true);
        $selected = [];
        foreach ($providers as $symbol => $owner) {
            if (isset($removed[$owner])) {
                $this->excluded[$symbol] = $owner;
            } else {
                $selected[$symbol] = $owner;
            }
        }
        $this->fingerprint = hash('sha256', serialize([$files, $selected]));
        $this->report = [
            'candidates' => count($retained) + count($pruned),
            'roots' => $roots,
            'retained' => $retained,
            'pruned' => $pruned,
            'fallback' => $fallback,
            'elapsedMs' => round((microtime(true) - $started) * 1000, 2),
        ];
    }

    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    public function summary(): string
    {
        $message = sprintf(
            'Tree shaking: %d PHP files, %d roots, %d retained, %d pruned (%.2f ms)',
            $this->report['candidates'], count($this->report['roots']),
            count($this->report['retained']), count($this->report['pruned']), $this->report['elapsedMs'],
        );
        return $this->report['fallback'] === '' ? $message : $message . ', fallback: ' . $this->report['fallback'];
    }

    public function writeReport(string $directory): void
    {
        AtomicFile::write($directory . '/reports/reachability.json', json_encode(
            $this->report,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        ) . PHP_EOL);
    }

    /** Check late dependencies before publishing incremental conversion metadata. */
    public function verify(array $uses): void
    {
        foreach ($uses as $file => $symbols) {
            foreach ($symbols as $symbol) {
                if (isset($this->excluded[$symbol])) {
                    throw new \RuntimeException(
                        "Tree shaking missed {$symbol} in {$file}, provided by {$this->excluded[$symbol]}. "
                        . 'Rebuild without --tree-shaking.',
                    );
                }
            }
        }
    }
}
