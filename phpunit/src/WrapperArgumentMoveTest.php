<?php

use PHPUnit\Framework\TestCase;
use TypePhp\CompilerTest;

final class WrapperArgumentMoveTest extends TestCase
{
    public function testWrapperConsumesOnlyDeadByValueWrappers(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $file = __DIR__ . '/../code/wrapper-argument-move.php';
        $compiler->addFiles([$file]);
        $compiler->prepareFile($file);
        $cppFile = $compiler->convertFile($file);
        $code = file_get_contents($cppFile);

        $this->assertStringContainsString(
            'php_phpunit_wrapper_argument_move(php::takeValue(arg_value),php::takeValue(arg_text),'
            . 'php::takeValue(arg_items),php::takeValue(arg_object),arg_count,arg_reference,'
            . 'php::takeValue(arg_rest));',
            $code,
        );
        $this->assertStringNotContainsString('php::takeValue(arg_count)', $code);
        $this->assertStringNotContainsString('php::takeValue(arg_reference)', $code);
        $this->assertStringContainsString(
            'php_phpunitwrapperargumentmovetarget__consume(this_, php::takeValue(arg_value));',
            $code,
        );
        $this->assertStringNotContainsString('php::takeValue(this_)', $code);
        $this->assertMatchesRegularExpression(
            '/ZEND_METHOD\(PhpunitWrapperArgumentMoveTarget, visit\) \{\s*php::Object this_\(typephp_static_method_scope\(execute_data\)\);/',
            $code,
        );
        $this->assertMatchesRegularExpression(
            '/ZEND_METHOD\(PhpunitWrapperArgumentMoveTarget, consume\) \{\s*php::Object this_\(&execute_data->This\);/',
            $code,
        );
        $this->assertStringContainsString('raw_arg_text = php::getCallArgView(1);', $code);
        $this->assertStringContainsString('arg_text = php::toStringExact(raw_arg_text);', $code);
        $this->assertStringContainsString('raw_arg_count = php::getCallArgView(4);', $code);
        $this->assertStringContainsString('raw_arg_key = php::getCallArgView(1);', $code);
        $this->assertStringContainsString('raw_arg_step = php::getCallArg(1, ', $code);
        $this->assertStringContainsString('php::RefWrap<php::Int> wrap_arg_number(php::getCallArgByRef(0));', $code);
        $this->assertStringContainsString('wrap_arg_number.commit();', $code);
        $this->assertStringContainsString('php::BuiltinArrayRef(values).arg(), ([]() -> php::Array', $code);
    }
}
