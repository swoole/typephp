<?php

use TypePhp\CompilerTest;

/**
 * An outer `??` re-parses its left operand (the preg_replace_callback call),
 * so the callback closure used to be emitted several times. Only the last
 * emission is wired into newCompiledClosure(); the earlier generations
 * were discarded, and with them the materialized `tmp = php::exists(...)`
 * statement of the inner `??` guard, leaving the live copy reading an
 * uninitialized temporary (guard always true). Every emitted closure must
 * emit its own `??` reads, including both inline and materialized guards.
 */
final class ClosureRepeatedCoalesceCodegenTest extends \BaseTest
{
    public function testEveryClosureGenerationMaterializesCoalesceGuard(): void
    {
        $code = $this->compileFixture();

        // The literal default can be consumed inline. The second fallback
        // reads a different offset and must remain lazy in every generation.
        $generations = substr_count($code, 'static const php::CompiledClosureSignature');
        self::assertGreaterThan(0, $generations);

        self::assertSame(
            $generations,
            preg_match_all('~typephp_field_or[(]php::empty_string, m, 1L*[)]~', $code),
            'every generation of the closure must perform the inline ?? read',
        );
        self::assertSame(
            $generations,
            preg_match_all('~typephp_fetch_dim[(]tmp_var_[0-9]+, m, 2L*[)]~', $code),
            'every generation of the closure must materialize its ?? guard in its own context',
        );
    }

    private function compileFixture(): string
    {
        global $translator;

        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/closure-repeated-coalesce-codegen.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $generated = $compiler->convertFile($source);
        $code = file_get_contents($generated);

        self::assertIsString($code);
        return $code;
    }
}
