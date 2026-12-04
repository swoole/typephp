#pragma once

#include <phpx.h>

// Audit-only ABI: the implementation lives in a separately linked DSO.
namespace typephp_audit {
php::Int byteAt(const php::String &bytes, php::Int offset);
}
