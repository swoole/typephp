<?php

use TypePhp\CompilerTest;

final class StringOperationsTest extends BaseTest
{
    public function testGuardedCallsRequireStableOperandsAndSupportedSignatures(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/string-operations.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));

        $simple = $this->body($code, 'simplestringops');
        $methods = $this->body($code, 'methodstringops');
        $fallback = $this->body($code, 'otherstringops');
        foreach (['str_repeat', 'str_pad', 'htmlspecialchars', 'strtr', 'substr_trim'] as $name) {
            $helper = 'typephp_mixed_' . $name . '(';
            self::assertSame($name === 'str_repeat' ? 2 : 1, substr_count($simple, $helper), $name);
            self::assertStringNotContainsString($helper, $fallback);
            if (in_array($name, ['str_repeat', 'str_pad', 'htmlspecialchars'], true)) {
                self::assertStringContainsString($helper, $methods);
            }
        }
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::Array php_' . $name . '\\([^\\n]*\\) \\{(.*?)\\n\\}/s', $code, $match));
        return $match[1];
    }
}
