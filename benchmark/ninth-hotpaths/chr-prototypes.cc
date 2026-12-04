#include "chr-prototypes.h"
#include <phpx_helper.h>

namespace typephp_audit {

php::String chrChecked(const php::Variant &value, zend_function *function) {
    // Only already-valid native bytes bypass Zend parameter validation and
    // PHP 8.5's out-of-range deprecation. Every other input retains that path.
    const auto *raw = value.unwrap_ptr();
    if (Z_TYPE_P(raw) == IS_LONG && static_cast<zend_ulong>(Z_LVAL_P(raw)) <= 255) {
        return php::String(zend_one_char_string[Z_LVAL_P(raw)], php::Ctor::Copy);
    }
    return php::toString(php::call(function, php::VarList{value}));
}

}  // namespace typephp_audit
