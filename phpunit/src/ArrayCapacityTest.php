<?php

use TypePhp\CompilerTest;

final class ArrayCapacityTest extends BaseTest
{
    public function testOnlyEligibleFixedStorageReceivesCapacityHints(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/array-capacity.php';
        $translator->addFiles([$source]);
        $translator->prepareFile($source);
        $code = file_get_contents($translator->convertFile($source));
        $body = static function (string $name) use ($code): string {
            self::assertSame(1, preg_match('/php::Array php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
            return $match[1];
        };
        self::assertStringContainsString('withCapacityHint(size)', $body('predictedFor'));
        self::assertStringContainsString('withCapacityHint(64L)', $body('predictedConstant'));
        self::assertStringContainsString('withCapacityHint(input.count())', $body('predictedForeach'));
        foreach (['filteredForeach', 'effectfulFor', 'changedBound', 'mixedInput', 'referenceBound', 'tinyConstant', 'capacityMixed', 'unpacked'] as $name) {
            self::assertStringNotContainsString('withCapacityHint', $body($name), $name);
        }
    }
}
