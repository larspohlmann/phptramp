<?php

declare(strict_types=1);

namespace PhpTramp\Tests\Report;

use PhpTramp\Report\LimitClause;
use PhpTramp\Report\Thresholds;
use PHPUnit\Framework\TestCase;

final class LimitClauseTest extends TestCase
{
    public function testNamesEveryEnabledTierInOrder(): void
    {
        $clause = new LimitClause(new Thresholds(3, 2, 4, 9));

        self::assertSame(
            'limit: 3 hops, warn-limit: 2 hops, subject-limit: 9 hops, min-classes: 4 classes',
            $clause->describe(),
        );
    }

    public function testOmitsDisabledTiersAndUsesSingularForms(): void
    {
        $clause = new LimitClause(new Thresholds(1, null, 1, 0));

        self::assertSame('limit: 1 hop, min-classes: 1 class', $clause->describe());
    }
}
