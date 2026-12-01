#pragma once
#include <phpx.h>

// Audit only: retain the compiler's surrounding values/evaluation order.
// Noinline helpers model a runtime boundary; production APIs need regression
// coverage and cross-platform declarations before adoption.
namespace typephp_fourth_audit {

__attribute__((noinline, noipa)) inline bool present(const php::Array &array, const php::String &key, php::Var &result) {
    zval *value = zend_symtable_find(array.array(), key.str());
    if (!value) { result = nullptr; return false; }
    result = value;
    ZVAL_DEREF(value);
    return Z_TYPE_P(value) != IS_NULL && Z_TYPE_P(value) != IS_UNDEF;
}
__attribute__((noinline, noipa)) inline bool present(const php::Array &array, php::Int key, php::Var &result) {
    zval *value = zend_hash_index_find(array.array(), static_cast<zend_ulong>(key));
    if (!value) { result = nullptr; return false; }
    result = value;
    ZVAL_DEREF(value);
    return Z_TYPE_P(value) != IS_NULL && Z_TYPE_P(value) != IS_UNDEF;
}
__attribute__((noinline, noipa)) inline bool present(const php::Array &array, const php::String &key) {
    zval *value = zend_symtable_find(array.array(), key.str());
    if (!value) { return false; }
    ZVAL_DEREF(value);
    return Z_TYPE_P(value) != IS_NULL && Z_TYPE_P(value) != IS_UNDEF;
}

// Eligible only for compiler-proven distinct, nonnumeric literal string keys.
__attribute__((noinline, noipa)) inline php::Array uniqueMap(const php::StrKeyMap &items) {
    zval result;
    ZVAL_ARR(&result, zend_new_array(items.size()));
    for (const auto &item : items) {
        zval copy;
        ZVAL_COPY(&copy, item.second.direct_ptr());
        zend_hash_add_new(Z_ARRVAL(result), item.first, &copy);
    }
    return php::Array(&result, php::Ctor::Move);
}

__attribute__((noinline, noipa)) inline void appendInteger(php::Array &array, php::Int value) {
    zval item;
    ZVAL_LONG(&item, value);
    zval *root = array.unwrap_ptr();
    SEPARATE_ARRAY(root);
    add_next_index_zval(root, &item);
}

inline void overwriteIntegerSlot(zval *slot, php::Int value) {
    zval old;
    ZVAL_COPY_VALUE(&old, slot);
    ZVAL_LONG(slot, value);
    zval_ptr_dtor(&old);
    php::throwErrorIfOccurred();
}
__attribute__((noinline, noipa)) inline void storeInteger(php::Array &array, const php::String &key, php::Int value) {
    zval *root = array.unwrap_ptr();
    SEPARATE_ARRAY(root);
    zval *slot = zend_symtable_find(Z_ARRVAL_P(root), key.str());
    if (slot && Z_TYPE_P(slot) != IS_REFERENCE) {
        overwriteIntegerSlot(slot, value);
    } else {
        // Retain the existing writable-view path for reference/missing slots.
        array.item(key, true) = value;
    }
}
__attribute__((noinline, noipa)) inline void storeInteger(php::Array &array, php::Int key, php::Int value) {
    zval *root = array.unwrap_ptr();
    SEPARATE_ARRAY(root);
    zval *slot = zend_hash_index_find(Z_ARRVAL_P(root), static_cast<zend_ulong>(key));
    if (slot && Z_TYPE_P(slot) != IS_REFERENCE) {
        overwriteIntegerSlot(slot, value);
    } else {
        array.item(key, true) = value;
    }
}
}
