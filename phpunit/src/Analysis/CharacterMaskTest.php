<?php

namespace TypePhp\Tests;

use PHPUnit\Framework\TestCase;
use TypePhp\Analysis\CharacterMask;

final class CharacterMaskTest extends TestCase
{
    public function testMappedTrimMatchesNativePhpForEveryByte(): void
    {
        $bytes = pack('C*', ...range(0, 255));
        $default = " \t\n\r\0\x0B";
        $defaultMask = CharacterMask::parse($default);
        foreach ([$bytes, strtolower($bytes), strtr($bytes, "- \0\xff", " x\xff\0"), strrev($bytes)] as $map) {
            foreach ([null, '', 'a..z', "\0..\x1f\xff", '0..9-'] as $characters) {
                $mask = $characters === null ? null : CharacterMask::parse($characters);
                $actual = CharacterMask::beforeMapping($mask, $map) ?? $defaultMask;
                for ($byte = 0; $byte < 256; ++$byte) {
                    self::assertSame(
                        trim($map[$byte], $characters ?? $default) === '',
                        (bool) (ord($actual[$byte >> 3]) & (1 << ($byte & 7))),
                    );
                }
            }
        }
    }
}
