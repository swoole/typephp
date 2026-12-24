<?php

namespace TypePhp\Tests\NativeClass;

use TypePhp\Exception\TestError;

final class NativeClassNullInitAssignmentTest extends \BaseTest
{
    public function testNullInitializedLocalReportsTypedVariableDiagnostic(): void
    {
        try {
            $this->compile('native-class-null-init-assign.php');
            $this->fail('Expected compilation to reject the Native object assignment');
        } catch (TestError $error) {
            $message = $error->getMessage();
            $this->assertStringContainsString(
                'Cannot assign Native object `NullInitAssignItem` to local variable `$found`',
                $message,
            );
            $this->assertStringContainsString(
                'initialized as a dynamic/mixed value (for example with `null`)',
                $message,
            );
            $this->assertStringContainsString(
                'return `?NullInitAssignItem` from the selection helper',
                $message,
            );
            $this->assertStringNotContainsString('Native objects cannot be stored in PHP arrays', $message);
        }
    }
}
