<?php

declare(strict_types=1);

namespace PhpTramp\Index;

/**
 * A single method parameter with its structural facts and classified fate.
 */
final class ParamInfo
{
    /**
     * @param list<ForwardSite> $forwards
     */
    public function __construct(
        public readonly string $name,
        public readonly int $position,
        public readonly ParamFate $fate,
        public readonly array $forwards,
        public readonly bool $byRef,
        public readonly bool $variadic,
        public readonly ?string $type,
        /** Fate is Used and every use is a `$this->prop = $p` store (or promoted). */
        public readonly bool $storedOnly = false,
    ) {
    }

    /** The method works on this value: it is the first parameter and every forward keeps the callee's result. */
    public function delegatesAsSubject(): bool
    {
        if ($this->position !== 0 || $this->forwards === []) {
            return false;
        }

        foreach ($this->forwards as $forward) {
            if (! $forward->keepsResult) {
                return false;
            }
        }

        return true;
    }
}
