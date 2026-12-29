<?php

final class GuardedReferenceBranchesTest extends BaseTest
{
    public function testOnlyMatchingKeysAndInvariantOperandsAreSpecialized(): void
    {
        global $translator;
        $this->compile('guarded-reference-branches.php');
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/guarded-reference-branches.php';
        $code = file_get_contents($translator->getCppFile($file));
        foreach ([
            'typephp_try_update_property_index<',
            'typephp_try_update_integer_property<',
            'typephp_integer_bound_callback<',
            'typephp_try_sum_offset_range(',
        ] as $helper) {
            self::assertSame(1, substr_count($code, $helper), $helper);
        }
    }
}
