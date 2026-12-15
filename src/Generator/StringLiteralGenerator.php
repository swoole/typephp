<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Generator;

use TypePhp\Type;

/** Collect storage before the C++ table or statement that refers to it. */
final class StringLiteralGenerator
{
    // MSVC C2026 counts decoded bytes, before the terminating NUL.
    private const MAX_LITERAL_BYTES = 16383;

    private string $declarations = '';

    public static function fitsLiteral(string $bytes): bool
    {
        return strlen($bytes) <= self::MAX_LITERAL_BYTES;
    }

    public static function escape(string $bytes): string
    {
        $escaped = addcslashes($bytes, "\\\"\n\r\t\v\f\0\x01..\x1f\x7f..\xff");
        return str_replace('??', '\?\?', $escaped);
    }

    /** Both forms are char arrays, so sizeof(expr) - 1 preserves embedded NULs. */
    public function emit(string $bytes, string $name): string
    {
        if (self::fitsLiteral($bytes)) {
            return '"' . self::escape($bytes) . '"';
        }

        $this->declarations .= 'static const char ' . $name . '[] = {'
            . self::byteInitializer($bytes) . '};' . PHP_EOL;
        return $name;
    }

    public function declarations(): string
    {
        return $this->declarations;
    }

    /** Expression-only sites such as parameter initializers have no declaration scope. */
    public static function inlineString(string $bytes): string
    {
        $strings = new self();
        $value = $strings->emit($bytes, 'bytes');
        $expr = Type::STR . '{ZEND_STRL(' . $value . ')}';
        if ($strings->declarations === '') {
            return $expr;
        }
        return '([]() {' . $strings->declarations . 'return ' . $expr . ';}())';
    }

    public static function byteInitializer(string $bytes, bool $unsigned = false): string
    {
        $out = '';
        $length = strlen($bytes);
        for ($i = 0; $i < $length; ++$i) {
            if ($i % 32 === 0) {
                $out .= PHP_EOL . "\t";
            }
            $byte = ord($bytes[$i]);
            // A high byte would be a narrowing list initializer on signed-char targets.
            $out .= !$unsigned && $byte > 127 ? 'static_cast<char>(' . $byte . '), ' : $byte . ', ';
        }
        return $out . '0';
    }
}
