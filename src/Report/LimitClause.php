<?php

declare(strict_types=1);

namespace PhpTramp\Report;

/**
 * The parenthesised threshold summary in the text and pretty footers
 * ("limit: 3 hops, warn-limit: 2 hops, subject-limit: 8 hops, min-classes: 4
 * classes"), naming only the tiers that are switched on.
 */
final class LimitClause
{
    private readonly Pluralizer $pluralizer;

    public function __construct(private readonly Thresholds $thresholds)
    {
        $this->pluralizer = new Pluralizer();
    }

    public function describe(): string
    {
        $parts = ['limit: ' . $this->hops($this->thresholds->limit)];
        if ($this->thresholds->warnLimit !== null) {
            $parts[] = 'warn-limit: ' . $this->hops($this->thresholds->warnLimit);
        }
        if ($this->thresholds->subjectLimit !== null) {
            $parts[] = 'subject-limit: ' . $this->hops($this->thresholds->subjectLimit);
        }
        if ($this->thresholds->minClasses > 0) {
            $parts[] = 'min-classes: ' . $this->thresholds->minClasses
                . ' ' . $this->pluralizer->of($this->thresholds->minClasses, 'class', 'classes');
        }

        return implode(', ', $parts);
    }

    private function hops(int $count): string
    {
        return $count . ' ' . $this->pluralizer->of($count, 'hop');
    }
}
