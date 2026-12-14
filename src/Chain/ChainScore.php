<?php

declare(strict_types=1);

namespace PhpTramp\Chain;

/**
 * The numbers a finding is judged by, derived once from its hops: how many
 * hands the value passed through, how many of those worked on it, and how many
 * distinct classes it visited.
 */
final class ChainScore
{
    private function __construct(
        public readonly int $hops,
        public readonly int $subjectHops,
        public readonly int $classes,
    ) {
    }

    /**
     * @param list<Hop> $hops the forwarding hops, terminal excluded
     * @param list<Hop> $fullChain the rendered chain, terminal included when it has one
     */
    public static function of(array $hops, array $fullChain): self
    {
        $scoring = array_values(array_filter($hops, static fn (Hop $hop): bool => ! $hop->viaParent));

        return new self(
            count($scoring),
            count(array_filter($scoring, static fn (Hop $hop): bool => $hop->subject)),
            self::distinctClasses($fullChain),
        );
    }

    /**
     * The class count: distinct declaring classes the value visited. A
     * `parent::` delegator is skipped because the base it delegates into is the
     * same object and stands in for it — but only when that base is actually in
     * the chain. A chain ending at a delegator (its base is outside the index,
     * e.g. `extends \RuntimeException`) has nothing downstream to represent it,
     * so its class counts; the value really did cross into it.
     *
     * @param list<Hop> $chain
     */
    private static function distinctClasses(array $chain): int
    {
        $classes = [];
        $lastIndex = count($chain) - 1;
        foreach ($chain as $index => $hop) {
            if ($hop->class === null || ($hop->viaParent && $index !== $lastIndex)) {
                continue;
            }
            $classes[$hop->class] = true;
        }

        return count($classes);
    }
}
