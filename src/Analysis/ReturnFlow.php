<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** Structured exits which can bypass a required return. Returns and throws have no normal successor. */
final class ReturnFlow
{
    private const NEXT = 0;

    public static function canFallThrough(array $statements): bool
    {
        return self::sequence($statements) !== [];
    }

    /** In structured code, break and continue also bypass the next statement. */
    public static function reachesNextStatement(array $statements): bool
    {
        return isset(self::sequence($statements)[self::NEXT]);
    }

    /** @return array<int, true> Zero means fallthrough, positive levels break, negative levels continue. */
    private static function sequence(array $statements): array
    {
        $exits = [self::NEXT => true];
        foreach ($statements as $statement) {
            if (!isset($exits[self::NEXT])) {
                break;
            }
            unset($exits[self::NEXT]);
            $exits += self::statement($statement);
        }
        return $exits;
    }

    private static function statement(Stmt $stmt): array
    {
        $next = [self::NEXT => true];
        if ($stmt instanceof Stmt\Return_ || ($stmt instanceof Stmt\Expression
            && ($stmt->expr instanceof Expr\Throw_ || $stmt->expr instanceof Expr\Exit_))) {
            return [];
        }
        if ($stmt instanceof Stmt\Goto_) {
            // A jump can bypass any following return. Its label is outside structured analysis.
            return [PHP_INT_MAX => true];
        }
        if ($stmt instanceof Stmt\Break_ || $stmt instanceof Stmt\Continue_) {
            $level = $stmt->num instanceof Node\Scalar\Int_ ? $stmt->num->value : 1;
            return [($stmt instanceof Stmt\Break_ ? $level : -$level) => true];
        }
        if ($stmt instanceof Stmt\If_) {
            $exits = $stmt->else ? self::sequence($stmt->else->stmts) : $next;
            foreach ([$stmt, ...$stmt->elseifs] as $branch) {
                $exits += self::sequence($branch->stmts);
            }
            return $exits;
        }
        if ($stmt instanceof Stmt\TryCatch) {
            $finally = $stmt->finally ? self::sequence($stmt->finally->stmts) : $next;
            if (!isset($finally[self::NEXT])) {
                return $finally;
            }
            unset($finally[self::NEXT]);
            foreach ([$stmt, ...$stmt->catches] as $branch) {
                $finally += self::sequence($branch->stmts);
            }
            return $finally;
        }
        if ($stmt instanceof Stmt\Switch_) {
            $exits = [];
            $default = false;
            foreach ($stmt->cases as $case) {
                $default = $default || $case->cond === null;
                // A case that falls through reaches the following case.
                unset($exits[self::NEXT]);
                $exits += self::sequence($case->stmts);
            }
            return self::leaveLevel($exits, true) + ($default ? [] : $next);
        }
        if ($stmt instanceof Stmt\While_ || $stmt instanceof Stmt\For_ || $stmt instanceof Stmt\Do_
            || $stmt instanceof Stmt\Foreach_) {
            $condition = match (true) {
                $stmt instanceof Stmt\For_ => $stmt->cond[array_key_last($stmt->cond)] ?? null,
                $stmt instanceof Stmt\Foreach_ => $stmt->expr,
                default => $stmt->cond,
            };
            $canStop = $stmt instanceof Stmt\Foreach_ || ($condition !== null
                && !($condition instanceof Expr\ConstFetch && strtolower($condition->name->toString()) === 'true')
                && !($condition instanceof Node\Scalar\Int_ && $condition->value !== 0));
            $exits = self::leaveLevel(self::sequence($stmt->stmts), $canStop);
            return $canStop && !$stmt instanceof Stmt\Do_ ? $exits + $next : $exits;
        }
        return $next;
    }

    private static function leaveLevel(array $exits, bool $canStop): array
    {
        $outer = [];
        foreach ($exits as $level => $_) {
            if ($level > 0) {
                $outer[$level - 1] = true;
            } elseif ($level < -1) {
                $outer[$level + 1] = true;
            } elseif ($canStop) {
                $outer[self::NEXT] = true;
            }
        }
        return $outer;
    }
}
