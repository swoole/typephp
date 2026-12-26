#pragma once
#include <stdexcept>

namespace lib {
// Each digit identifies one cleanup event. 4 is the PHP finalizer.
inline thread_local int events = 0;

template<int Id>
struct Resource {
    explicit Resource(bool fail = false) {
        if (fail) {
            throw std::runtime_error("member");
        }
    }
    ~Resource() noexcept {
        events = events * 10 + Id;
    }
};

template<class T, int N>
class Reader {
protected:
    T value;
    explicit Reader(T n) : value(n) {
        if (n < 0) {
            throw std::invalid_argument("negative");
        }
    }
    T result() const { return value + N; }
public:
    virtual php::Int read() = 0;
    virtual ~Reader() noexcept = default;
};
}  // namespace lib
