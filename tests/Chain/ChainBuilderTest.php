<?php

declare(strict_types=1);

namespace PhpTramp\Tests\Chain;

use PhpTramp\Chain\ChainBuilder;
use PhpTramp\Chain\Finding;
use PhpTramp\Chain\TerminalKind;
use PhpTramp\Index\Indexer;
use PhpTramp\Resolve\CallResolver;
use PhpTramp\Resolve\ClassHierarchy;
use PHPUnit\Framework\TestCase;

final class ChainBuilderTest extends TestCase
{
    private string $file = '';

    protected function tearDown(): void
    {
        if ($this->file !== '' && is_file($this->file)) {
            unlink($this->file);
        }
    }

    /**
     * @return list<Finding>
     */
    private function build(string $code): array
    {
        $this->file = tempnam(sys_get_temp_dir(), 'phptramp') . '.php';
        file_put_contents($this->file, $code);
        $index = (new Indexer())->index([$this->file]);
        $resolver = new CallResolver($index, new ClassHierarchy($index));

        return (new ChainBuilder($resolver))->build($index);
    }

    public function testReadmeThreeHopChain(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class Controller { public function handle(Cfg $config): void { (new ServiceA())->process($config); } } '
            . 'class ServiceA { public function process(Cfg $config): void { (new ServiceB())->run($config); } } '
            . 'class ServiceB { public function run(Cfg $config): void { new Mailer($config); } } '
            . 'class Mailer { private Cfg $c; '
            . 'public function __construct(Cfg $config) { $this->c = $config; } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertSame('config', $finding->param);
        self::assertSame('Demo\Controller::handle', $finding->origin);
        self::assertSame('Demo\Mailer::__construct', $finding->terminal);
        self::assertSame(TerminalKind::Stored, $finding->terminalKind);
        self::assertSame(3, $finding->hops);
        self::assertSame(4, $finding->classes);
        self::assertCount(4, $finding->chain);
        self::assertSame([
            'Demo\Controller::handle: method:process -> Demo\ServiceA::process',
            'Demo\ServiceA::process: method:run -> Demo\ServiceB::run',
            'Demo\ServiceB::run: new:Demo\Mailer -> Demo\Mailer::__construct',
        ], $finding->trace);
    }

    public function testUseAtSecondHopEndsChain(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { (new B())->step($p); } } '
            . 'class B { public function step(Cfg $p): void { $p->run(); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame(1, $findings[0]->hops);
        self::assertSame('Demo\B::step', $findings[0]->terminal);
        self::assertSame(TerminalKind::Used, $findings[0]->terminalKind);
    }

    public function testForwardsInExclusiveBranchesYieldOneFindingPerBranch(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { '
            . 'if (random_int(0, 1) === 1) { (new B())->left($p); } else { (new C())->right($p); } } } '
            . 'class B { public function left(Cfg $p): void { $p->x(); } } '
            . 'class C { public function right(Cfg $p): void { $p->y(); } }';

        $findings = $this->build($code);
        self::assertCount(2, $findings);
        self::assertSame('Demo\A::go', $findings[0]->origin);
        self::assertSame('Demo\A::go', $findings[1]->origin);
        $terminals = [$findings[0]->terminal, $findings[1]->terminal];
        sort($terminals);
        self::assertSame(['Demo\B::left', 'Demo\C::right'], $terminals);
    }

    public function testChainStartsAtTheTrueOriginRegardlessOfDeclarationOrder(): void
    {
        // The origin method is declared last, after a mid-chain node. Proper
        // origin detection (no incoming edge) must still start the chain at it —
        // not at whichever pure-forward node is indexed first.
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class Mid { public function relay(Cfg $config): void { (new Sink())->store($config); } } '
            . 'class Sink { public function store(Cfg $config): void { $config->x(); } } '
            . 'class Origin { public function start(Cfg $config): void { (new Mid())->relay($config); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame('Demo\Origin::start', $findings[0]->origin);
        self::assertSame(2, $findings[0]->hops);
    }

    public function testUsedTerminalThatAlsoForwardsDoesNotContinuePastIt(): void
    {
        // B::step reads $p (so it is a Used terminal) but also forwards it. The
        // chain ends at the use; it must not walk on into C.
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { (new B())->step($p); } } '
            . 'class B { public function step(Cfg $p): void { $p->x(); (new C())->y($p); } } '
            . 'class C { public function y(Cfg $p): void { $p->z(); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame('Demo\B::step', $findings[0]->terminal);
        self::assertSame(TerminalKind::Used, $findings[0]->terminalKind);
    }

    public function testByRefCalleeTerminatesAsByRef(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { (new B())->mut($p); } } '
            . 'class B { public function mut(Cfg &$p): void {} }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame(TerminalKind::ByRef, $findings[0]->terminalKind);
        self::assertSame('Demo\B::mut', $findings[0]->terminal);
    }

    public function testUnusedCalleeTerminatesAsUnused(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { (new B())->ignore($p); } } '
            . 'class B { public function ignore(Cfg $p): void {} }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame(TerminalKind::Unused, $findings[0]->terminalKind);
    }

    public function testFanOutCalleeTerminatesAsFanOut(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { (new B())->consume($p); } } '
            . 'class B { public function consume(Cfg $p): void { (new C())->x($p); (new D())->y($p); } } '
            . 'class C { public function x(Cfg $p): void { $p->go(); } } '
            . 'class D { public function y(Cfg $p): void { $p->go(); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertSame('Demo\A::go', $finding->origin);
        self::assertSame('Demo\B::consume', $finding->terminal);
        self::assertSame(TerminalKind::FanOut, $finding->terminalKind);
        self::assertSame(1, $finding->hops);
        self::assertCount(2, $finding->chain);
        self::assertSame('Demo\B::consume', $finding->chain[1]->fqmn);
    }

    /**
     * A fan-out method consumes its own parameter, so a chain that would start
     * there has no pass-through node at all and is not tramp data.
     */
    public function testOriginThatFansOutIsNotReported(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { (new B())->x($p); (new C())->y($p); } } '
            . 'class B { public function x(Cfg $p): void { $p->go(); } } '
            . 'class C { public function y(Cfg $p): void { $p->go(); } }';

        self::assertSame([], $this->build($code));
    }

    public function testForwardIntoUnknownUserFunctionTerminatesAsExternal(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { phptramp_unknown_helper($p); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame(TerminalKind::External, $findings[0]->terminalKind);
        self::assertNull($findings[0]->terminal);
        self::assertCount(1, $findings[0]->chain);
        self::assertSame(
            ['Demo\A::go: function:phptramp_unknown_helper -> external: function not in index'],
            $findings[0]->trace,
        );
    }

    public function testChainEndingInInternalFunctionIsAUsedTerminal(): void
    {
        $code = '<?php namespace Demo; '
            . 'class A { public function go(string $p): void { (new B())->normalize($p); } } '
            . 'class B { public function normalize(string $p): string { return trim($p); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertSame('Demo\A::go', $finding->origin);
        self::assertSame('Demo\B::normalize', $finding->terminal);
        self::assertSame(TerminalKind::Used, $finding->terminalKind);
        self::assertSame(1, $finding->hops);
        self::assertSame(2, $finding->classes);
        self::assertCount(2, $finding->chain);
        self::assertSame('Demo\B::normalize', $finding->chain[1]->fqmn);
        self::assertNull($finding->chain[1]->forwardLine);
        self::assertSame([
            'Demo\A::go: method:normalize -> Demo\B::normalize',
            'Demo\B::normalize: function:trim -> use: internal function trim()',
        ], $finding->trace);
    }

    public function testLongChainEndingInInternalFunctionCountsOneFewerHop(): void
    {
        $code = '<?php namespace Demo; '
            . 'class A { public function go(string $p): void { (new B())->step($p); } } '
            . 'class B { public function step(string $p): void { (new C())->finish($p); } } '
            . 'class C { public function finish(string $p): string { return trim($p); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertSame('Demo\C::finish', $finding->terminal);
        self::assertSame(TerminalKind::Used, $finding->terminalKind);
        self::assertSame(2, $finding->hops);
        self::assertSame([
            'Demo\A::go: method:step -> Demo\B::step',
            'Demo\B::step: method:finish -> Demo\C::finish',
            'Demo\C::finish: function:trim -> use: internal function trim()',
        ], $finding->trace);
    }

    public function testInternalFunctionUseInOneArmDoesNotStopTheOtherArmsForward(): void
    {
        // B::relay stays a hop (its two forwards sit in exclusive arms), and one
        // of them lands in an internal function. Recording that use terminates
        // only its own branch: the walk must go on to the remaining forward.
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { (new B())->relay($p); } } '
            . 'class B { public function relay(Cfg $p): void { '
            . 'if (random_int(0, 1) === 1) { count($p); } else { (new C())->y($p); } } } '
            . 'class C { public function y(Cfg $p): void { $p->z(); } }';

        $findings = $this->build($code);
        self::assertCount(2, $findings);

        $terminals = [];
        foreach ($findings as $finding) {
            self::assertSame('Demo\A::go', $finding->origin);
            self::assertSame(TerminalKind::Used, $finding->terminalKind);
            $terminals[] = $finding->terminal;
        }
        sort($terminals);
        self::assertSame(['Demo\B::relay', 'Demo\C::y'], $terminals);
    }

    public function testOriginForwardingOnlyToInternalFunctionIsNotReported(): void
    {
        $code = '<?php namespace Demo; '
            . 'class A { public function go(string $p): void { trim($p); } }';

        self::assertSame([], $this->build($code));
    }

    public function testMultipleImplementationsTruncateWithNote(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'interface Handler { public function handle(Cfg $p): void; } '
            . 'class H1 implements Handler { public function handle(Cfg $p): void { $p->x(); } } '
            . 'class H2 implements Handler { public function handle(Cfg $p): void { $p->y(); } } '
            . 'class A { public function go(Handler $h, Cfg $p): void { $h->handle($p); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame(TerminalKind::Truncated, $findings[0]->terminalKind);
        self::assertNull($findings[0]->terminal);
        self::assertContains('truncated: 2 implementations', $findings[0]->notes);
        self::assertSame(
            ['Demo\A::go: method:handle -> truncated: 2 implementations'],
            $findings[0]->trace,
        );
    }

    public function testDirectRecursionIsReportedOnceAndTerminates(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { $this->go($p); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame('Demo\A::go', $findings[0]->origin);
        self::assertContains('(recursive)', $findings[0]->notes);
    }

    public function testEntrylessCycleIsReportedOnce(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function a(Cfg $p): void { $this->b($p); } '
            . 'public function b(Cfg $p): void { $this->a($p); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame('Demo\A::a', $findings[0]->origin);
        self::assertContains('(recursive)', $findings[0]->notes);
    }

    public function testChainBuilderDoesNotApplyLimit(): void
    {
        // A single-hop chain must still be returned; thresholding is the caller's job.
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $p): void { (new B())->step($p); } } '
            . 'class B { public function step(Cfg $p): void { $p->run(); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame(1, $findings[0]->hops);
    }

    public function testFindingsAreSortedByOriginLocationThenParam(): void
    {
        // Two independent origins in the same file; ZZ declared first but on a
        // later line, so line-order (not declaration text) drives the sort.
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class Early { public function go(Cfg $p): void { (new Sink())->take($p); } } '
            . 'class Late { public function go(Cfg $p): void { (new Sink())->take($p); } } '
            . 'class Sink { public function take(Cfg $p): void { $p->x(); } }';

        $findings = $this->build($code);
        self::assertCount(2, $findings);
        self::assertSame('Demo\Early::go', $findings[0]->origin);
        self::assertSame('Demo\Late::go', $findings[1]->origin);
    }

    public function testFindingsFromOneOriginAreSortedByParamName(): void
    {
        // Both params originate on the same method (same file and line), so only
        // the parameter name breaks the tie; 'aaa' must sort before 'bbb' even
        // though 'bbb' is declared first.
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class A { public function go(Cfg $bbb, Cfg $aaa): void { (new S())->x($bbb); (new S())->y($aaa); } } '
            . 'class S { public function x(Cfg $p): void { $p->u(); } public function y(Cfg $p): void { $p->u(); } }';

        $findings = $this->build($code);
        self::assertCount(2, $findings);
        self::assertSame('aaa', $findings[0]->param);
        self::assertSame('bbb', $findings[1]->param);
    }

    public function testParentDelegationScoresNeitherAHopNorAClass(): void
    {
        $code = '<?php namespace Demo; '
            . 'class Base { private ?\Throwable $p = null; '
            . 'public function __construct(?\Throwable $previous = null) { $this->p = $previous; } } '
            . 'class Sub extends Base { '
            . 'public function __construct(?\Throwable $previous = null) { parent::__construct($previous); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertSame('Demo\Sub::__construct', $finding->origin);
        self::assertSame('Demo\Base::__construct', $finding->terminal);
        self::assertSame(TerminalKind::Stored, $finding->terminalKind);
        self::assertSame(0, $finding->hops);
        self::assertSame(1, $finding->classes);
        self::assertTrue($finding->chain[0]->viaParent);
        self::assertFalse($finding->chain[1]->viaParent);
    }

    /**
     * A delegator is discounted because the base it delegates into stands in
     * for it — so when that base is outside the index (`extends
     * \RuntimeException`), nothing downstream represents the delegator and its
     * class must count. Otherwise the value visibly crosses Controller into
     * ThinException while the header claims a single class.
     */
    public function testParentDelegationIntoAnExternalBaseStillCountsItsClass(): void
    {
        $code = '<?php namespace Demo; '
            . 'class ThinException extends \RuntimeException { '
            . 'public function __construct(?\Throwable $previous) { parent::__construct(\'boom\', 0, $previous); } } '
            . 'class Controller { '
            . 'public function handle(?\Throwable $previous): void { throw new ThinException($previous); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertSame('Demo\Controller::handle', $finding->origin);
        self::assertSame(TerminalKind::External, $finding->terminalKind);
        self::assertSame(1, $finding->hops);
        self::assertSame(2, $finding->classes);
        self::assertCount(2, $finding->chain);
        self::assertTrue($finding->chain[1]->viaParent);
    }

    public function testCollaboratorHopAfterParentDelegationStillScores(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class Base { public function __construct(Cfg $config) { (new Mailer())->send($config); } } '
            . 'class Sub extends Base { public function __construct(Cfg $config) { parent::__construct($config); } } '
            . 'class Mailer { private ?Cfg $c = null; '
            . 'public function send(Cfg $config): void { $this->c = $config; } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertSame('Demo\Sub::__construct', $finding->origin);
        self::assertSame('Demo\Mailer::send', $finding->terminal);
        self::assertSame(1, $finding->hops);
        self::assertSame(2, $finding->classes);
        self::assertCount(3, $finding->chain);
    }

    public function testCollaboratorHopBeforeParentDelegationStillScores(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class Caller { public function handle(Cfg $config): void { (new Sub())->accept($config); } } '
            . 'class Base { private ?Cfg $c = null; '
            . 'public function accept(Cfg $config): void { $this->c = $config; } } '
            . 'class Sub extends Base { '
            . 'public function accept(Cfg $config): void { parent::accept($config); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertSame('Demo\Caller::handle', $finding->origin);
        self::assertSame('Demo\Base::accept', $finding->terminal);
        self::assertSame(1, $finding->hops);
        self::assertSame(2, $finding->classes);
    }

    public function testSelfDelegationIsAnOrdinaryHop(): void
    {
        $code = '<?php namespace Demo; class Cfg {} '
            . 'class Service { '
            . 'public function handle(Cfg $config): void { self::store($config); } '
            . 'private static function store(Cfg $config): void { (new Sink())->keep($config); } } '
            . 'class Sink { private ?Cfg $c = null; '
            . 'public function keep(Cfg $config): void { $this->c = $config; } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);
        self::assertSame(2, $findings[0]->hops);
        self::assertSame(2, $findings[0]->classes);
    }

    public function testSubjectChainCountsSubjectHops(): void
    {
        $code = '<?php namespace Demo; class Chain { '
            . 'public static function first(string $p): string { return self::second($p); } '
            . 'public static function second(string $p): string { return self::third($p); } '
            . 'public static function third(string $p): string { return self::last($p); } '
            . 'public static function last(string $p): string { return $p . "!"; } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertSame(3, $finding->hops);
        self::assertSame(3, $finding->subjectHops);
        self::assertSame(0, $finding->rideAlongHops());
        self::assertSame([true, true, true], array_map(
            static fn ($hop): bool => $hop->subject,
            $finding->forwardingHops(),
        ));
    }

    public function testMixedChainSplitsCounts(): void
    {
        $code = '<?php namespace Demo; class R { public function __construct(public string $v) {} } '
            . 'class Post { '
            . 'public function media(?R $embed, string $url): ?R { return $embed ?? $this->fallback($url); } '
            . 'private function fallback(string $url): R { return new R(self::link($url, "x")); } '
            . 'private static function link(string $url, string $label): string '
            . '{ return sprintf("%s", esc($url)); } } '
            . 'function esc(string $value): string { return htmlspecialchars($value) . "!"; }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertSame(3, $finding->hops);
        self::assertSame(2, $finding->subjectHops);
        self::assertSame(1, $finding->rideAlongHops());
        self::assertSame([false, true, true], array_map(
            static fn ($hop): bool => $hop->subject,
            $finding->forwardingHops(),
        ));
    }

    public function testParentDelegatorIsNeverSubject(): void
    {
        $code = '<?php namespace Demo; '
            . 'class Base { public function make(string $p): string { return $p . "!"; } } '
            . 'class Sub extends Base { '
            . 'public function make(string $p): string { return parent::make($p); } }';

        $findings = $this->build($code);
        self::assertCount(1, $findings);

        $finding = $findings[0];
        self::assertTrue($finding->chain[0]->viaParent);
        self::assertFalse($finding->chain[0]->subject);
        self::assertSame(0, $finding->hops);
        self::assertSame(0, $finding->subjectHops);
    }
}
