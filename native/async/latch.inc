<?php

namespace Std;

use TypePhp\Async\AsyncHandle;
use TypePhp\Async\Completion;

final class Latch
{
    use AsyncHandle;
    use Completion;

    private int $remaining;
    private array $results = [];

    private function __construct(int $count)
    {
        if ($count < 0) {
            throw new \ValueError('Latch count must be non-negative');
        }
        $this->remaining = $count;
        $this->completed = $count === 0;
    }

    public static function create(int $count): self
    {
        return new self($count);
    }

    public function done(int|string $key, mixed $value): void
    {
        if ($this->remaining === 0) {
            throw new \LogicException('Latch has already completed');
        }
        if (\array_key_exists($key, $this->results)) {
            throw new \LogicException('Duplicate latch key');
        }
        $this->results[$key] = $value;
        $this->remaining--;
        if ($this->remaining === 0) {
            $this->finish();
        }
    }

    public function wait(float $timeout = -1.0): array
    {
        $this->waitForCompletion($timeout);
        return $this->results;
    }
}
