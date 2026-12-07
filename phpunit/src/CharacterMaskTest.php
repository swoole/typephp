<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

use TypePhp\Analysis\CharacterMask;

/**
 * @internal
 * @coversNothing
 */
final class CharacterMaskTest extends BaseTest
{
    public function testOnlyWarningFreeMasksAreCompiledWithPhpByteMembership(): void
    {
        $masks = ['', '.', '..', '...', '...z', 'a..z', 'z..a', 'a..', '..z', 'a..b..c',
            '0..9A..Za..z', "\0..\xff", "\xff..\0", "\0\xff", '[]', "\x80..\xff"];
        $previous = [''];
        for ($length = 1; $length <= 5; $length++) {
            $next = [];
            foreach ($previous as $prefix) {
                foreach (['.', 'a', 'b'] as $byte) {
                    $next[] = $prefix . $byte;
                }
            }
            array_push($masks, ...$next);
            $previous = $next;
        }
        foreach (array_unique($masks) as $mask) {
            $warnings = 0;
            set_error_handler(static function () use (&$warnings): bool {
                $warnings++;
                return true;
            });
            try {
                trim('', $mask);
            } finally {
                restore_error_handler();
            }
            $compiled = CharacterMask::parse($mask);
            if ($warnings > 0) {
                self::assertNull($compiled, bin2hex($mask));
                continue;
            }
            $expected = str_repeat("\0", 32);
            for ($byte = 0; $byte < 256; $byte++) {
                if (trim(chr($byte), $mask) === '') {
                    $index = $byte >> 3;
                    $expected[$index] = chr(ord($expected[$index]) | (1 << ($byte & 7)));
                }
            }
            self::assertSame($expected, $compiled, bin2hex($mask));
        }
    }
}
