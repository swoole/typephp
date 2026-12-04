#include "prototypes.h"

namespace typephp_audit {

php::Int byteAt(const php::String &bytes, php::Int offset) {
    const auto position = bytes.offset(offset);
    if (UNEXPECTED(position == -1)) {
        // Retain the original SDK read/diagnostic path for invalid offsets.
        const auto fallback = bytes.offsetGet(offset);
        return fallback.empty() ? 0 : static_cast<php::Int>(static_cast<unsigned char>(fallback.data()[0]));
    }
    return static_cast<php::Int>(static_cast<unsigned char>(bytes.data()[position]));
}

}  // namespace typephp_audit
