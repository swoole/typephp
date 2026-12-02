#pragma once

// Audit-only helpers for known mutable public fields. Production helpers must
// live in PHPX .cc and receive the compiler-proven declaration and lexical scope.
namespace seventh_audit {
inline zval *slot(const php::Variant &object, uint32_t offset, zend_class_entry *expected) {
    if (EXPECTED(object.isObject() && object.ce() == expected
        && object.object()->handlers->read_property == zend_std_read_property
        && !(OBJ_EXTRA_FLAGS(object.object()) & (IS_OBJ_LAZY_UNINITIALIZED | IS_OBJ_LAZY_PROXY)))) {
        zval *value = OBJ_PROP(object.object(), offset);
        ZVAL_DEREF(value);
        return value;
    }
    return nullptr;
}
__attribute__((noipa)) php::Bool readBool(const php::Variant &object, uint32_t offset,
                                        zend_class_entry *expected, const php::String &name) {
    zval *value = slot(object, offset, expected);
    if (EXPECTED(value && (Z_TYPE_P(value) == IS_TRUE || Z_TYPE_P(value) == IS_FALSE))) {
        return Z_TYPE_P(value) == IS_TRUE;
    }
    return php::toBool(typephp_read_property_scoped(object, name, nullptr, php::AttrMode::Get));
}
__attribute__((noipa)) php::Float readFloat(const php::Variant &object, uint32_t offset,
                                          zend_class_entry *expected, const php::String &name) {
    zval *value = slot(object, offset, expected);
    if (EXPECTED(value && Z_TYPE_P(value) == IS_DOUBLE)) { return Z_DVAL_P(value); }
    return php::toFloat(typephp_read_property_scoped(object, name, nullptr, php::AttrMode::Get));
}
__attribute__((noipa)) php::Int countProperty(const php::Variant &object, uint32_t offset,
                                             zend_class_entry *expected, const php::String &name) {
    zval *value = slot(object, offset, expected);
    if (EXPECTED(value && Z_TYPE_P(value) == IS_ARRAY)) { return zend_hash_num_elements(Z_ARR_P(value)); }
    return php::fn::count(typephp_read_property_scoped(object, name, nullptr, php::AttrMode::Get));
}
// Preserve ordinary Zend min/max selection, including first-operand ties,
// signed zero and NaN. Do not replace these with fmin/fmax or assume the
// frameless opcode's edge-case selection is identical to the regular handler.
inline php::Float minFloat(php::Float left, php::Float right) { return left > right ? right : left; }
inline php::Float maxFloat(php::Float left, php::Float right) { return left < right ? right : left; }
}  // namespace seventh_audit
