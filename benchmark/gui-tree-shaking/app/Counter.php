<?php

final class Counter
{
    private int $count = 0;

    public function change(int $step): void
    {
        $this->count += $step;
    }

    public function reset(): void
    {
        $this->count = 0;
    }

    public function value(): int
    {
        return $this->count;
    }
}
