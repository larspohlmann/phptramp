<?php

declare(strict_types=1);

namespace PhpTramp\Report;

use PhpTramp\Chain\Finding;

/**
 * The one-line human-readable description of a finding, shared verbatim by
 * every machine reporter (GitHub annotation title, Checkstyle message, SARIF
 * message.text) so the wording never drifts between them.
 */
final class FindingMessage
{
    private readonly Pluralizer $pluralizer;

    public function __construct()
    {
        $this->pluralizer = new Pluralizer();
    }

    public function describe(Finding $finding): string
    {
        return '$' . $finding->param . ': ' . $this->hopClause($finding)
            . ' (terminal: ' . $this->terminalClause($finding) . ')';
    }

    /**
     * The hop-and-class count shared by every human-readable header; splits
     * the hop count only when subject hops are present so subject-free
     * findings read exactly as before.
     */
    public function hopClause(Finding $finding): string
    {
        return $finding->hops . ' pass-through ' . $this->pluralizer->of($finding->hops, 'hop')
            . $this->hopSplit($finding)
            . ' across ' . $finding->classes . ' ' . $this->pluralizer->of($finding->classes, 'class', 'classes');
    }

    private function hopSplit(Finding $finding): string
    {
        if ($finding->subjectHops === 0) {
            return '';
        }

        return ' (' . $finding->rideAlongHops() . ' ride-along, ' . $finding->subjectHops . ' subject)';
    }

    /** Shared with {@see SummaryReporter}'s "Top 10 longest chains" column. */
    public function terminalClause(Finding $finding): string
    {
        if ($finding->terminal === null) {
            return $finding->terminalKind->value;
        }

        return $finding->terminal . ' [' . $finding->terminalKind->value . ']';
    }
}
