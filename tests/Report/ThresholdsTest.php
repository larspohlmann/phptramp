<?php

declare(strict_types=1);

namespace PhpTramp\Tests\Report;

use PhpTramp\Chain\Finding;
use PhpTramp\Chain\TerminalKind;
use PhpTramp\Console\InvalidArgsException;
use PhpTramp\Report\Severity;
use PhpTramp\Report\Thresholds;
use PHPUnit\Framework\TestCase;

final class ThresholdsTest extends TestCase
{
    public function testSeverityOfIsErrorAtLimit(): void
    {
        $thresholds = new Thresholds(3, null);

        self::assertSame(Severity::Error, $thresholds->severityOf($this->findingWithHops(3)));
    }

    public function testSeverityOfIsErrorAboveLimit(): void
    {
        $thresholds = new Thresholds(3, null);

        self::assertSame(Severity::Error, $thresholds->severityOf($this->findingWithHops(5)));
    }

    public function testSeverityOfIsWarningBetweenWarnLimitAndLimit(): void
    {
        $thresholds = new Thresholds(3, 2);

        self::assertSame(Severity::Warning, $thresholds->severityOf($this->findingWithHops(2)));
    }

    public function testSeverityOfIsNullBelowWarnLimit(): void
    {
        $thresholds = new Thresholds(3, 2);

        self::assertNull($thresholds->severityOf($this->findingWithHops(1)));
    }

    public function testSeverityOfIsNullBelowLimitWhenWarnLimitIsNull(): void
    {
        $thresholds = new Thresholds(3, null);

        self::assertNull($thresholds->severityOf($this->findingWithHops(2)));
    }

    public function testConstructorThrowsWhenWarnLimitEqualsLimit(): void
    {
        $this->expectException(InvalidArgsException::class);

        new Thresholds(3, 3);
    }

    public function testConstructorThrowsWhenWarnLimitAboveLimit(): void
    {
        $this->expectException(InvalidArgsException::class);

        new Thresholds(2, 3);
    }

    public function testMinClassesGatesBothTiersWhenClassesBelowMinimum(): void
    {
        $thresholds = new Thresholds(3, 2, minClasses: 5);

        self::assertNull($thresholds->severityOf($this->findingWithHopsAndClasses(5, 4)));
    }

    public function testMinClassesBoundaryReportsAtExactlyMinClasses(): void
    {
        $thresholds = new Thresholds(3, 2, minClasses: 4);

        self::assertSame(Severity::Error, $thresholds->severityOf($this->findingWithHopsAndClasses(3, 4)));
    }

    public function testMinClassesZeroIsOffAndReportsNormally(): void
    {
        $thresholds = new Thresholds(3, null, minClasses: 0);

        self::assertSame(Severity::Error, $thresholds->severityOf($this->findingWithHopsAndClasses(3, 1)));
    }

    public function testLimitZeroDisablesErrorTierButWarnTierStillFires(): void
    {
        $thresholds = new Thresholds(0, 4);

        self::assertSame(Severity::Warning, $thresholds->severityOf($this->findingWithHopsAndClasses(5, 1)));
    }

    public function testLimitZeroDisablesErrorTierAndExitCodeStaysZero(): void
    {
        $thresholds = new Thresholds(0, null, subjectLimit: 0);

        self::assertNull($thresholds->severityOf($this->findingWithHopsAndClasses(99, 1)));
    }

    public function testWarnLimitZeroIsNormalizedToNullAndDisablesWarnTier(): void
    {
        $thresholds = new Thresholds(6, 0);

        self::assertNull($thresholds->warnLimit);
        self::assertNull($thresholds->severityOf($this->findingWithHopsAndClasses(4, 1)));
    }

    public function testGuardAllowsLimitZeroWithPositiveWarnLimit(): void
    {
        new Thresholds(0, 4);

        $this->expectNotToPerformAssertions();
    }

    public function testGuardAllowsWarnLimitZeroWithPositiveLimit(): void
    {
        new Thresholds(6, 0);

        $this->expectNotToPerformAssertions();
    }

    public function testGuardStillThrowsWhenBothPositiveAndWarnLimitAtLimit(): void
    {
        $this->expectException(InvalidArgsException::class);

        new Thresholds(6, 6);
    }

    public function testGuardStillThrowsWhenBothPositiveAndWarnLimitAboveLimit(): void
    {
        $this->expectException(InvalidArgsException::class);

        new Thresholds(3, 5);
    }

    public function testLimitJudgesRideAlongHopsOnly(): void
    {
        $thresholds = new Thresholds(3, 0);

        self::assertNull($thresholds->severityOf($this->findingWithSubjectHops(3, 1)));
    }

    public function testSubjectLimitWarnsOnTotalHops(): void
    {
        $thresholds = new Thresholds(4, 3, subjectLimit: 5);

        self::assertSame(Severity::Warning, $thresholds->severityOf($this->findingWithSubjectHops(5, 4)));
    }

    public function testErrorWinsOverSubjectWarning(): void
    {
        $thresholds = new Thresholds(2, 0, subjectLimit: 3);

        self::assertSame(Severity::Error, $thresholds->severityOf($this->findingWithSubjectHops(3, 0)));
    }

    public function testDefaultSubjectLimitIsEight(): void
    {
        self::assertSame(8, (new Thresholds(6, 4))->subjectLimit);
    }

    public function testDefaultSubjectLimitClearsHighWarnLimit(): void
    {
        self::assertSame(10, (new Thresholds(12, 9))->subjectLimit);
    }

    public function testDefaultSubjectLimitUsesLimitWhenWarnOff(): void
    {
        self::assertSame(11, (new Thresholds(10, 0))->subjectLimit);
    }

    public function testExplicitSubjectLimitAtWarnLimitIsRejected(): void
    {
        $this->expectException(InvalidArgsException::class);

        new Thresholds(6, 4, 0, 4);
    }

    public function testExplicitSubjectLimitAtLimitIsRejectedWhenWarnOff(): void
    {
        $this->expectException(InvalidArgsException::class);

        new Thresholds(6, 0, 0, 6);
    }

    public function testExplicitSubjectLimitAboveBarIsKept(): void
    {
        self::assertSame(5, (new Thresholds(6, 4, 0, 5))->subjectLimit);
    }

    public function testZeroDisablesSubjectTier(): void
    {
        $thresholds = new Thresholds(6, 4, 0, 0);

        self::assertNull($thresholds->subjectLimit);
        self::assertNull($thresholds->severityOf($this->findingWithSubjectHops(20, 20)));
    }

    public function testMinClassesGatesSubjectTier(): void
    {
        $thresholds = new Thresholds(6, 4, 3, 8);

        self::assertNull($thresholds->severityOf($this->findingWithSubjectHops(9, 9, 2)));
    }

    public function testHasWarnTierWhenOnlyTheRideAlongWarnLimitIsSet(): void
    {
        self::assertTrue((new Thresholds(6, 4, 0, 0))->hasWarnTier());
    }

    public function testHasWarnTierWhenOnlyTheSubjectTierIsEnabled(): void
    {
        self::assertTrue((new Thresholds(6, 0, 0, 9))->hasWarnTier());
    }

    public function testHasNoWarnTierWhenBothWarnTiersAreOff(): void
    {
        self::assertFalse((new Thresholds(6, 0, 0, 0))->hasWarnTier());
    }

    private function findingWithHops(int $hops): Finding
    {
        return new Finding('p', 'Demo\A::go', 'Demo\A::sink', TerminalKind::Used, $hops, 0, [], 1, [], []);
    }

    private function findingWithHopsAndClasses(int $hops, int $classes): Finding
    {
        return new Finding('p', 'Demo\A::go', 'Demo\A::sink', TerminalKind::Used, $hops, 0, [], $classes, [], []);
    }

    private function findingWithSubjectHops(int $hops, int $subjectHops, int $classes = 1): Finding
    {
        return new Finding(
            'p',
            'Demo\A::go',
            'Demo\A::sink',
            TerminalKind::Used,
            $hops,
            $subjectHops,
            [],
            $classes,
            [],
            [],
        );
    }
}
