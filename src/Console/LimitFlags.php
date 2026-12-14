<?php

declare(strict_types=1);

namespace PhpTramp\Console;

/**
 * The numeric reporting thresholds (`--limit`, `--warn-limit`,
 * `--subject-limit`, `--min-classes`) travel together as a unit, so
 * ArgvParser holds them behind one field — keeping its own field count under
 * PHPMD's ceiling without losing the 1:1 mapping onto Options.
 */
final class LimitFlags
{
    public function __construct(
        public int $limit,
        public ?int $warnLimit,
        public ?int $subjectLimit,
        public int $minClasses,
    ) {
    }
}
