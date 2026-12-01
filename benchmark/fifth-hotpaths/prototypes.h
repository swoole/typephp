#pragma once

// Benchmark-only experiments. Normal Compiler/PHPX sources are unchanged.
#include <phpx.h>
#include <phpx_helper.h>

namespace typephp_fifth_audit {

// Match a future library call boundary rather than assuming cross-library inlining.
[[gnu::noipa]] static php::Int readInteger(const php::Array &values, php::Int key) {
    zval *slot = zend_hash_index_find(values.array(), static_cast<zend_ulong>(key));
    if (slot != nullptr) {
        ZVAL_DEREF(slot);
        if (EXPECTED(Z_TYPE_P(slot) == IS_LONG)) { return Z_LVAL_P(slot); }
    }
    // Keep existing missing-key diagnostics and all non-integer conversions.
    return php::toInt(values.get(key));
}
[[gnu::noipa]] static php::Int readInteger(const php::Array &values, const php::String &key) {
    zval *slot = zend_symtable_find(values.array(), key.str());
    if (slot != nullptr) {
        ZVAL_DEREF(slot);
        if (EXPECTED(Z_TYPE_P(slot) == IS_LONG)) { return Z_LVAL_P(slot); }
    }
    return php::toInt(values.get(key));
}
[[gnu::noipa]] static php::Int readIntegerLiteral(const php::Array &values, const php::String &key) {
    // This caller proves the literal is a nonnumeric string.
    zval *slot = zend_hash_find(values.array(), key.str());
    if (slot != nullptr) {
        ZVAL_DEREF(slot);
        if (EXPECTED(Z_TYPE_P(slot) == IS_LONG)) { return Z_LVAL_P(slot); }
    }
    return php::toInt(values.get(key));
}

template <typename T>
[[gnu::noipa]] static void writeScalar(const php::Object &object, uint32_t offset,
                                         zend_class_entry *expected, T value) {
    // The benchmark's final class declares a public, mutable int/double slot.
    // Production lowering must prove the declaration and retain all slow paths.
    if (EXPECTED(object.isObject() && object.ce() == expected
        && object.object()->handlers->write_property == zend_std_write_property
        && !(OBJ_EXTRA_FLAGS(object.object()) & (IS_OBJ_LAZY_UNINITIALIZED | IS_OBJ_LAZY_PROXY)))) {
        zval *slot = OBJ_PROP(object.object(), offset);
        if constexpr (std::is_same_v<T, php::Int>) {
            if (EXPECTED(Z_TYPE_P(slot) == IS_LONG)) { ZVAL_LONG(slot, value); return; }
        } else if constexpr (std::is_same_v<T, php::Bool>) {
            if (EXPECTED(Z_TYPE_P(slot) == IS_FALSE || Z_TYPE_P(slot) == IS_TRUE)) { ZVAL_BOOL(slot, value); return; }
        } else {
            if (EXPECTED(Z_TYPE_P(slot) == IS_DOUBLE)) { ZVAL_DOUBLE(slot, value); return; }
        }
    }
    object.attr(static_cast<uintptr_t>(offset), php::AttrMode::Update) = value;
}

[[gnu::noipa]] static bool instanceOf(const php::Variant &value, zend_class_entry *expected) {
    const zval *raw = value.unwrap_ptr();
    return Z_TYPE_P(raw) == IS_OBJECT && expected != nullptr
        && instanceof_function(Z_OBJCE_P(raw), expected);
}
}
