<?php

declare(strict_types=1);

namespace PhpTramp\Index;

use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Expression;

/**
 * Decides whether a call's return value is consumed. Requires the `parent`
 * attribute to be set on the node.
 */
final class ResultUse
{
    /**
     * A bare statement discards the value, and so does a throw: the value only
     * becomes the exception. Everything else (return, assignment, argument,
     * operand, chain, `new`, `??`, echo) consumes it.
     */
    public static function isKept(CallLike $call): bool
    {
        $ancestor = $call->getAttribute('parent');
        if ($ancestor instanceof Expression) {
            return false;
        }

        // Arg and ArrayItem are not Expr, so only a Stmt ends the walk.
        while ($ancestor instanceof Node && ! $ancestor instanceof Stmt) {
            if ($ancestor instanceof Throw_) {
                return false;
            }
            $ancestor = $ancestor->getAttribute('parent');
        }

        return true;
    }
}
