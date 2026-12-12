<?php

namespace TypePhp\Analysis\ValueFlow;

/** Unseen is analysis state, never PHP's runtime undefined-variable value. */
final class LatticeValue
{
    public const int UNSEEN = 0;
    public const int CONSTANT = 1;
    /** All incoming values are strings of this byte length, possibly with different contents. */
    public const int STRING_LENGTH = 2;
    public const int OVERDEFINED = 3;

    public int $state;
    public mixed $value;

    public function __construct(int $state = self::UNSEEN, mixed $value = null)
    {
        $this->state = $state;
        $this->value = $value;
    }

    public function stringLength(): ?int
    {
        if ($this->state === self::STRING_LENGTH) {
            return $this->value;
        }
        return $this->state === self::CONSTANT && is_string($this->value) ? strlen($this->value) : null;
    }

    public function merge(self $other): bool
    {
        if ($this->state === self::OVERDEFINED || $other->state === self::UNSEEN) {
            return false;
        }
        if ($this->state === self::UNSEEN) {
            $this->state = $other->state;
            $this->value = $other->value;
            return true;
        }
        if ($this->state === $other->state && $this->value === $other->value) {
            return false;
        }
        $length = $this->stringLength();
        if ($length !== null && $length === $other->stringLength()) {
            if ($this->state === self::STRING_LENGTH) {
                return false;
            }
            $this->state = self::STRING_LENGTH;
            $this->value = $length;
        } else {
            $this->state = self::OVERDEFINED;
            $this->value = null;
        }
        return true;
    }
}
