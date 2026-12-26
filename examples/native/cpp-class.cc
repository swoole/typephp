// 由 cpp-class.stub.php 生成；#[CxxInclude] 声明的头文件由该专用头统一引入
#include <php_cppnativeclass.h>
#include <limits>
#include <stdexcept>

namespace {
std::size_t checkedCapacity(php::Int value) {
    if (value < 0 || static_cast<std::uintmax_t>(value) > (std::numeric_limits<std::size_t>::max)()) {
        throw std::invalid_argument("Buffer capacity is out of range");
    }
    return static_cast<std::size_t>(value);
}
}  // namespace

// stub 中的方法体为空；C++ Native Class 只生成声明，实际实现在 C++ 侧提供。
// 常量默认值由生成头 php_cppnativeclass.h 提供，
// 这里只初始化依赖构造参数或需要 C++ 运行时构造的字段；
// 初始化列表顺序需与字段声明顺序一致，由开发者自行保证。
php_cppnativeclass::php_cppnativeclass(php::Int a, php::Float b, php::Str c)
    : my_lib::BufferBase(checkedCapacity(a)),
      buffer(capacity()),
      socket(buffer),
      sharedBuffer(std::make_shared<my_lib::Buffer>(buffer.size())) {
    (void) b;
    (void) c;
}

php::Str php_cppnativeclass::run(php::Int x) {
    return php::Str(std::to_string(static_cast<long long>(x)));
}
