#pragma once

namespace eighth_audit {
// Restricted to emitted local slots/empty literals. Do not change Array() for
// SDK routines that directly write a newly allocated mutable hash table.
inline php::Array emptyArray() {
    return php::Array::emptyValue();
}

__attribute__((noipa)) php::Array arrayFill(php::Int start, php::Int count, const php::Variant &value) {
    if (UNEXPECTED(count < 0)) {
        php::throwException(zend_ce_value_error, "array_fill(): Argument #2 ($count) must be greater than or equal to 0");
        return emptyArray();
    }
    if (count == 0) { return emptyArray(); }
    if (UNEXPECTED(count > INT_MAX)) {
        php::throwException(zend_ce_value_error, "array_fill(): Argument #2 ($count) is too large");
        return emptyArray();
    }
    if (UNEXPECTED(start > ZEND_LONG_MAX - count + 1)) {
        php::throwError("Cannot add element to the array as the next element is already occupied");
        return emptyArray();
    }
    zend_array *dest = zend_new_array(static_cast<uint32_t>(count));
    zval copy;
    if (start == 0) {
        zend_hash_real_init_packed(dest);
        ZEND_HASH_FILL_PACKED(dest) {
            for (php::Int i = 0; i < count; ++i) {
                ZVAL_COPY(&copy, value.unwrap_ptr());
                ZEND_HASH_FILL_ADD(&copy);
            }
        }
        ZEND_HASH_FILL_END();
    } else {
        for (php::Int i = 0; i < count; ++i) {
            ZVAL_COPY(&copy, value.unwrap_ptr());
            zend_hash_index_update(dest, start + i, &copy);
        }
    }
    // Adopt the filled table without first allocating and destroying an empty one.
    return php::Array::adoptArray(dest);
}

// Keep the SDK's normalization order and integer-overflow-safe magnitudes.
// Production code should share this body in PHPX .cc with the nullable wrapper.
__attribute__((noipa)) php::String substring(const php::String &text, php::Int offset,
                                            bool has_length, php::Int length) {
    const size_t size = text.length();
    size_t start;
    if (offset < 0) {
        const size_t distance = static_cast<size_t>(-(offset + 1)) + 1;
        start = distance > size ? 0 : size - distance;
    } else { start = static_cast<size_t>(offset); }
    if (start >= size) { return php::String(); }
    const size_t remaining = size - start;
    size_t result_length = remaining;
    if (has_length) {
        if (length < 0) {
            const size_t omitted = static_cast<size_t>(-(length + 1)) + 1;
            if (omitted >= remaining) { return php::String(); }
            result_length = remaining - omitted;
        } else { result_length = std::min(static_cast<size_t>(length), remaining); }
    }
    // Existing PHPX String::offsetSet does not detach interned strings.
    // Retain a fresh result for those inputs so reuse does not expose that gap.
    if (result_length == size && !ZSTR_IS_INTERNED(text.str())) { return text; }
    return php::String(zend_string_init(text.data() + start, result_length, 0), php::Ctor::Move);
}

__attribute__((noipa)) php::String bin2hex(const php::String &value) {
    if (value.empty()) { return php::String(); }
    zend_string *result = zend_string_safe_alloc(2, value.length(), 0, 0);
    static constexpr char digits[] = "0123456789abcdef";
    for (size_t i = 0; i < value.length(); ++i) {
        const auto byte = static_cast<unsigned char>(value.data()[i]);
        ZSTR_VAL(result)[i * 2] = digits[byte >> 4];
        ZSTR_VAL(result)[i * 2 + 1] = digits[byte & 15];
    }
    ZSTR_VAL(result)[ZSTR_LEN(result)] = '\0';
    return php::String(result, php::Ctor::Move);
}
}  // namespace eighth_audit
