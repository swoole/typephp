<?php declare(strict_types=1);

namespace TypePhp\Syntax;

use PhpParser\ErrorHandler;
use PhpParser\Lexer\Emulative;
use PhpParser\Token;

final class Lexer extends Emulative
{
    // Private lexer ids, independent of both tokenizer and generated table ids.
    public const ASYNC = -1001;
    public const AWAIT = -1002;
    public const STD_GENERIC = -1003;
    private bool $usesAsync = false;

    public function usesAsync(): bool
    {
        return $this->usesAsync;
    }

    public function tokenize(string $code, ?ErrorHandler $errorHandler = null): array
    {
        $tokens = parent::tokenize($code, $errorHandler);
        $this->usesAsync = false;
        if (stripos($code, 'async') === false && stripos($code, 'await') === false
            && (!str_contains($code, '<') || stripos($code, 'std') === false)) {
            return $tokens;
        }

        $previous = null;
        foreach ($tokens as $i => $token) {
            if ($token->isIgnorable()) {
                continue;
            }
            if ($token->id === T_STRING
                && ($previous === null || $previous->is([T_CLOSE_TAG, T_ELSE, T_DO, ';', '{', '}', ':', ')', '=']))) {
                $word = strtolower($token->text);
                if ($word === 'async' || $word === 'await') {
                    $next = self::nextToken($tokens, $i);
                    if ($word === 'await' && $tokens[$next]->id === T_VARIABLE) {
                        $token->id = self::AWAIT;
                        $this->usesAsync = true;
                    } elseif ($word === 'async' && self::startsCall($tokens, $next)) {
                        $token->id = self::ASYNC;
                        $this->usesAsync = true;
                    }
                }
            }
            if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                && strcasecmp(ltrim($token->text, '\\'), 'std') === 0
                && !$previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
                && self::startsGeneric($tokens, $i)) {
                $token->id = self::STD_GENERIC;
            }
            $previous = $token;
        }
        return $tokens;
    }

    /** @param list<Token> $tokens */
    private static function startsGeneric(array $tokens, int $index): bool
    {
        $scope = self::nextToken($tokens, $index);
        if ($tokens[$scope]->id !== T_DOUBLE_COLON) {
            return false;
        }
        $member = self::nextToken($tokens, $scope);
        if (!in_array(strtolower($tokens[$member]->text), [
            'array', 'vector', 'map', 'orderedmap', 'list', 'dict', 'func',
        ], true)) {
            return false;
        }
        $open = self::nextToken($tokens, $member);
        if (!$tokens[$open]->is('<')) {
            return false;
        }
        // A class constant may also be the left operand of a comparison.
        // Only enter the dialect when the type argument list closes.
        for ($i = $open + 1; $tokens[$i]->id !== 0; ++$i) {
            if ($tokens[$i]->is('>')) {
                $after = $tokens[self::nextToken($tokens, $i)];
                return $after->is(['(', '{', ';', T_VARIABLE, T_ELLIPSIS,
                    T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG]);
            }
            if ($tokens[$i]->is([';', '{', '}', '<', T_VARIABLE, T_DOUBLE_COLON, T_BOOLEAN_AND, T_BOOLEAN_OR])) {
                break;
            }
        }
        return false;
    }

    /** @param list<Token> $tokens */
    private static function nextToken(array $tokens, int $index): int
    {
        do {
            ++$index;
        } while ($tokens[$index]->isIgnorable());
        return $index;
    }

    /** @param list<Token> $tokens */
    private static function startsCall(array $tokens, int $index): bool
    {
        $token = $tokens[$index];
        if ($token->is([T_STRING, T_VARIABLE, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC])) {
            return true;
        }
        // Preserve ordinary async(...) calls. Only an immediately invoked
        // parenthesized closure can start an async operand with '('.
        if ($token->text !== '(') {
            return false;
        }
        $first = self::nextToken($tokens, $index);
        if ($tokens[$first]->id === T_STATIC) {
            $first = self::nextToken($tokens, $first);
        }
        if (!$tokens[$first]->is([T_FUNCTION, T_FN])) {
            return false;
        }
        $depth = 1;
        while ($tokens[++$index]->id !== 0) {
            if ($tokens[$index]->is('(')) {
                ++$depth;
            } elseif ($tokens[$index]->is(')') && --$depth === 0) {
                return $tokens[self::nextToken($tokens, $index)]->text === '(';
            }
        }
        return false;
    }
}
