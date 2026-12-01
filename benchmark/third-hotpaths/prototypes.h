// Audit-only prototypes. These are not used by the compiler or PHPX runtime.
#pragma once

#include <array>
#include <cstring>
#include <phpx.h>

namespace typephp_audit {

inline bool sameInteger(const php::Variant &value, php::Int expected) {
    const zval *actual = value.unwrap_ptr();
    return Z_TYPE_P(actual) == IS_LONG && Z_LVAL_P(actual) == expected;
}

inline bool sameString(const php::Variant &value, const php::String &expected) {
    const zval *actual = value.unwrap_ptr();
    return Z_TYPE_P(actual) == IS_STRING && zend_string_equals(Z_STR_P(actual), expected.str());
}

template <size_t N>
php::String concatStrings(const std::array<const php::String *, N> &parts) {
    size_t length = 0;
    for (const auto *part : parts) {
        if (UNEXPECTED(part->length() > ZSTR_MAX_LEN - length)) {
            php::throwError("String size overflow");
            return {};
        }
        length += part->length();
    }
    zend_string *result = zend_string_alloc(length, false);
    char *position = ZSTR_VAL(result);
    for (const auto *part : parts) {
        memcpy(position, part->data(), part->length());
        position += part->length();
    }
    *position = '\0';
    return php::String(result, php::Ctor::Move);
}

inline php::Array packed(const php::ArrayList &values) {
    zval result;
    array_init_size(&result, static_cast<uint32_t>(values.size()));
    zend_hash_real_init(Z_ARRVAL(result), true);
    ZEND_HASH_FILL_PACKED(Z_ARRVAL(result)) {
        for (const auto &value : values) {
            zval copied;
            ZVAL_COPY(&copied, value.direct_ptr());
            ZEND_HASH_FILL_ADD(&copied);
        }
    } ZEND_HASH_FILL_END();
    return php::Array(&result, php::Ctor::Move);
}

} // namespace typephp_audit
