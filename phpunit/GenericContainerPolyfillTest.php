<?php

use PHPUnit\Framework\TestCase;

final class GenericContainerPolyfillTest extends TestCase
{
    public function testGenericContainersAreNotPhpPolyfills(): void
    {
        foreach (['Array', 'Vector', 'Map', 'OrderedMap', 'List', 'Dict'] as $kind) {
            self::assertFalse(method_exists(std::class, lcfirst($kind)));
            self::assertFalse(class_exists('Std' . $kind, false));
        }
    }
}
