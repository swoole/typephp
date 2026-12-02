// Analysis-only ELF interposition probe. Never link into the PHPX SDK.
// PROBE_MODE: 0 = original body, 1 = fuse array cursor calls,
//             2 = additionally copy integer values into plain scalar targets.
#include "phpx.h"

#ifndef PROBE_MODE
#define PROBE_MODE 0
#endif

namespace php {
bool ForeachIterator::nextValue(Variant &target) {
#if PROBE_MODE == 0
    if (!next()) { return false; }
    assignCurrentValue(target);
    return true;
#else
    if (mode_ != Mode::ArraySnapshot) {
        if (!next()) { return false; }
        assignCurrentValue(target);
        return true;
    }
    key_ready_ = false;
    // ArraySnapshot owns a plain array zval, captured by the original constructor.
    zend_array *array = Z_ARRVAL_P(array_.direct_ptr());
    while (position_ < array->nNumUsed) {
        zend_ulong index = position_++;
        zval *item = HT_IS_PACKED(array) ? array->arPacked + index : &array->arData[index].val;
        if (UNEXPECTED(Z_TYPE_P(item) == IS_UNDEF)) { continue; }
        current_position_ = index;
        value_ = item;
        ZVAL_DEREF(item);
#if PROBE_MODE == 2
        zval *destination = target.direct_ptr();
        // Excludes indirect views, references (including typed references),
        // string offsets, and refcounted values whose destructors must run.
        if (Z_TYPE_INFO_P(item) == IS_LONG && Z_TYPE_P(destination) <= IS_DOUBLE) {
            ZVAL_COPY_VALUE(destination, item);
            throwErrorIfOccurred();
        } else
#endif
        { target.copyFrom(item); }
        return true;
    }
    value_ = nullptr;
    return false;
#endif
}
}
