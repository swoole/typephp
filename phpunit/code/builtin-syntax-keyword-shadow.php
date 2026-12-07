<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

#[MethodsFor('*')]
class SyntaxKeywordProvider
{
    public static function lower(mixed $value): string
    {
        return 'provider';
    }
}
function syntaxKeyword(string $s): string
{
    return $s->substr(0, 2)->lower();
}
