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
    public const STD_CONVERSION = -1004;
    public const ASYNC_STATEMENT = -1005;

    private const TYPE_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY];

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
        $parameterOpen = null;
        $delimiters = [];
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
                    } elseif ($word === 'async' && $tokens[$next]->is('{')) {
                        // A standalone block ends at '}', an assigned expression needs a semicolon.
                        $token->id = $previous?->is('=') ? self::ASYNC : self::ASYNC_STATEMENT;
                        $this->usesAsync = true;
                    } elseif ($word === 'async' && self::startsCall($tokens, $next)) {
                        $token->id = self::ASYNC;
                        $this->usesAsync = true;
                    }
                }
            }
            // Only the direct contents of a formal parameter list are declarations.
            // Nested calls and arrays, including attribute arguments, use PHP expressions.
            if ($token->is([T_FUNCTION, T_FN]) && !$previous?->is(T_DOUBLE_COLON)) {
                $parameterOpen = self::parameterListOpen($tokens, $i);
            } elseif ($token->is(['(', '[', T_ATTRIBUTE])) {
                $delimiters[] = $i === $parameterOpen;
            } elseif ($token->is([')', ']'])) {
                array_pop($delimiters);
            }
            if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                && strcasecmp(ltrim($token->text, '\\'), 'std') === 0
                && !$previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
                && self::startsGeneric($tokens, $i, $previous, end($delimiters))) {
                $token->id = self::STD_GENERIC;
            }
            if ($previous?->id === T_OBJECT_OPERATOR && $token->id === T_STRING && $tokens[$i + 1]->is('<')
                && strncasecmp($token->text, 'toStd', 5) === 0) {
                $kind = strtolower(substr($token->text, 5));
                $end = self::genericEnd($tokens, $i + 1, $kind);
                $open = $end !== null && $tokens[$end]->is('>') ? self::nextToken($tokens, $end) : null;
                if ($open !== null && $tokens[$open]->is('(') && $tokens[self::nextToken($tokens, $open)]->is(')')) {
                    $token->id = self::STD_CONVERSION;
                }
            }
            $previous = $token;
        }
        return $tokens;
    }

    /** @param list<Token> $tokens */
    private static function parameterListOpen(array $tokens, int $index): ?int
    {
        $i = self::nextToken($tokens, $index);
        if ($tokens[$i]->is('&')) {
            $i = self::nextToken($tokens, $i);
        }
        // A method name can also be a reserved word.
        if ($tokens[$i]->id !== 0 && !$tokens[$i]->is('(')) {
            $i = self::nextToken($tokens, $i);
        }
        return $tokens[$i]->is('(') ? $i : null;
    }

    /** @param list<Token> $tokens */
    private static function startsGeneric(array $tokens, int $index, ?Token $previous, bool $inParameters): bool
    {
        $scope = self::nextToken($tokens, $index);
        if ($tokens[$scope]->id !== T_DOUBLE_COLON) {
            return false;
        }
        $member = self::nextToken($tokens, $scope);
        // Whitespace or a comment before '<' always leaves PHP comparisons intact.
        $open = $member + 1;
        if (!isset($tokens[$open]) || !$tokens[$open]->is('<')) {
            return false;
        }
        $name = strtolower($tokens[$member]->text);
        $end = self::genericEnd($tokens, $open, $name);
        if ($end === null || !$tokens[$end]->is('>')) {
            return false;
        }
        $after = $tokens[self::nextToken($tokens, $end)];
        if ($after->is('(')) {
            // A function signature cannot be constructed. Its colon could be
            // part of a ternary, e.g. $ok ? std::func<(A) : B > ($x).
            return $name !== 'func';
        }
        if ($after->is(['{', ';'])) {
            return $previous?->is(':') === true;
        }
        // f(std::map<A,B> $x) has two comparison arguments. Only a
        // parameter or property declaration can put a variable here.
        if (!$after->is([T_VARIABLE, T_ELLIPSIS, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG])) {
            return false;
        }
        return ($inParameters && $previous?->is(['(', ',', ']']))
            || $previous?->is([T_PUBLIC, T_PROTECTED, T_PRIVATE, T_PUBLIC_SET, T_PROTECTED_SET, T_PRIVATE_SET,
                T_STATIC, T_VAR, T_READONLY, T_FINAL, T_ABSTRACT]);
    }

    /** @param list<Token> $tokens */
    private static function genericEnd(array $tokens, int $open, string $name): ?int
    {
        $i = self::nextToken($tokens, $open);
        if ($name === 'func') {
            return self::signatureEnd($tokens, $i);
        }
        if (!in_array($name, GenericLowering::CONTAINERS, true)) {
            return null;
        }
        if (!$tokens[$i]->is(self::TYPE_TOKENS)) {
            return null;
        }
        $i = self::nextToken($tokens, $i);
        if ($name === 'vector' || $name === 'list') {
            return $i;
        }
        if (!$tokens[$i]->is(',')) {
            return null;
        }
        $i = self::nextToken($tokens, $i);
        if ($name !== 'array') {
            return $tokens[$i]->is(self::TYPE_TOKENS) ? self::nextToken($tokens, $i) : null;
        }
        if ($tokens[$i]->id === T_LNUMBER) {
            return self::nextToken($tokens, $i);
        }
        if (!$tokens[$i]->is('[')) {
            return null;
        }
        $i = self::nextToken($tokens, $i);
        if ($tokens[$i]->id !== T_LNUMBER) {
            return null;
        }
        while ($tokens[$i]->id === T_LNUMBER) {
            $i = self::nextToken($tokens, $i);
            if (!$tokens[$i]->is(',')) {
                break;
            }
            $i = self::nextToken($tokens, $i);
        }
        return $tokens[$i]->is(']') ? self::nextToken($tokens, $i) : null;
    }

    /** @param list<Token> $tokens */
    private static function signatureEnd(array $tokens, int $i): ?int
    {
        // PHP tokenizes single parameters such as (int) as casts.
        if ($tokens[$i]->is('(')) {
            $i = self::nextToken($tokens, $i);
            if (!$tokens[$i]->is(')')) {
                while (true) {
                    if (!$tokens[$i]->is(self::TYPE_TOKENS)) {
                        return null;
                    }
                    $i = self::nextToken($tokens, $i);
                    if ($tokens[$i]->id === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG) {
                        $i = self::nextToken($tokens, $i);
                    }
                    if (!$tokens[$i]->is(',')) {
                        break;
                    }
                    $i = self::nextToken($tokens, $i);
                }
                if (!$tokens[$i]->is(')')) {
                    return null;
                }
            }
        } elseif (!$tokens[$i]->is([T_INT_CAST, T_DOUBLE_CAST, T_STRING_CAST, T_BOOL_CAST,
            T_ARRAY_CAST, T_OBJECT_CAST, T_VOID_CAST])) {
            return null;
        }
        $i = self::nextToken($tokens, $i);
        if (!$tokens[$i]->is(':')) {
            return null;
        }
        $i = self::nextToken($tokens, $i);
        return $tokens[$i]->is(self::TYPE_TOKENS) ? self::nextToken($tokens, $i) : null;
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
