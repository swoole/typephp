# 泛型边界审查

本页供维护编译器时核对行为。语言规则见[泛型总览](GENERICS.md)。初次审查在 85 个独立代码片段和 8 个最小程序中检查了声明分析、C++ 生成及运行时行为。下表列出发现的问题及对应回归测试。

## 已处理的边界

| 范围 | 规则 | 回归测试 |
| --- | --- | --- |
| 局部原生回调 | 签名和初始化状态分别检查。循环体内的赋值无法证明循环后一定有值 | [编译诊断](../../phpunit/src/GenericSyntaxTest.php) |
| 接口 | 接口注册到 ZendVM。参数和返回值中的回调都不能含 Native Class | [编译诊断](../../phpunit/src/GenericSyntaxTest.php) |
| 回调属性 | 默认和重置后均为空。`isset` 和 `empty` 检查是否绑定，调用空回调抛出 PHP `Error` | [默认与重置](../../tests/compiler/generics/callback-property-reset.phpt) |
| 回调生命周期 | 复制保留绑定状态。先确定调用目标，再求值参数。重置属性不会中断本次调用 | [复制与重入](../../tests/compiler/generics/callback-property-lifetime.phpt) |
| 条件选择 | 三元表达式、`match` 和 `??` 保留同一原生签名，只执行选中分支 | [存在性与条件选择](../../tests/compiler/generics/native-callback-selection.phpt) |
| Box 所有权 | Zend 属性和返回值上的下标操作保持原 Box 存活，接收者只求值一次 | [属性和返回值](../../tests/compiler/generics/boxed-dimensions.phpt) |
| 容器属性 | 无显式初值时自动初始化。实例之间独立，静态属性在请求内共享。定长数组保留声明长度 | [容器默认值](../../tests/compiler/generics/property-defaults.phpt) |
| 显式初值 | List、Dict 的数组字面量默认值按声明检查键和值 | [编译诊断](../../phpunit/src/GenericSyntaxTest.php) |
| 类名 | 同一个类的不同大小写和导入别名可互换，父子类容器仍不可互换 | [类名解析](../../tests/compiler/generics/canonical-class-elements.phpt) |
| 空值 | 明确的 `null` 不能传给非空回调参数或写入普通具名类元素 | [编译诊断](../../phpunit/src/GenericSyntaxTest.php) |
| 键与元素 | 已知不匹配在编译期报错，动态错误抛出 `TypeError`，保留原值 | [严格读写](../../tests/compiler/generics/strict-writes.phpt) |
| 浮点元素 | 允许整数扩宽。运行时转换数组时保留来源及其引用关系 | [整数扩宽](../../tests/compiler/generics/float-widening.phpt) |

## 设计取舍

- 编译器只接受能证明已经初始化的原生回调局部变量。循环、异常处理或跳转导致证明不足时，可在进入控制结构前给局部变量赋值，再在分支中替换。参数和返回值签名相符时无需额外的运行时签名检查。
- 通过 PHP 数组或动态属性传递的值仍需检查实际类型。整体读取 List 或 Dict 属性得到普通 PHP 数组。跨强类型边界时，使用 `$obj->ids->toStdList<int>()` 等方法[显式恢复](TYPED_ARRAYS.md)。
- `int` 到 `float` 的扩宽只适用于值。不能改变容器契约、回调签名或引用参数的声明。Native Object 容器保留原有的空指针槽和 GC 规则。

## 语法层面还需验证的情况

现有 [GenericSyntaxTest](../../phpunit/src/GenericSyntaxTest.php) 已包含比较运算的 AST 对照、紧贴尖括号、非法嵌套、维度列表、旧工厂和关键词方法等用例。

- 对 `use ... as std` 或当前命名空间中的同名类，明确保留字的优先级。特别要验证 `f(std::map<A,B>($x))` 究竟表示一次构造还是两个比较表达式。
- 对同名用户方法、注释分隔的尖括号、`#[...]` 和带默认值的提升属性，检查错误定位和普通 PHP 的解析结果。
- 对 `?`、联合类型、交集类型及可变参数位置，逐项确定支持范围。不支持的组合应在前端给出针对性的诊断。

## 尚未覆盖的组合

| 场景 | 要验证的结果 |
| --- | --- |
| 继承、接口、trait 和跨文件别名 | 替换键、类、维度、引用位置或回调结果时，声明阶段给出一致诊断 |
| 库导入与增量构建 | 只改别名目标或签名时，调用方重新检查，结果与干净构建相同 |
| `match`、循环、`try/finally` | 所有可达正常出口遵守相同类型和初始化规则，未选中的分支没有副作用 |
| 闭包捕获、异步任务、生成器 | 不通过捕获或挂起把原生指针移入 Zend 值，已禁止的声明在前端报错 |
| 多次请求、克隆、静态属性、遍历时重入 | 回调捕获对象和容器持有的对象在正确时机释放，不跨请求残留 |
| 动态属性写入、反射、引用别名 | 错误写入不覆盖原值，无法拦截的写入在下一次强类型读取时检测 |
