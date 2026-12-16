# TypePHP 解析器

`upstream/` 是 [nikic/PHP-Parser](https://github.com/nikic/PHP-Parser) 的原始镜像，包含 `lib/`、`grammar/` 和 BSD 许可证。首次导入见 `070cb6eb`。当前标签与完整提交号记录在 [UPSTREAM](UPSTREAM)。语法讨论见 [RFC 审查稿](RFC_REVIEW.md)。

## 使用

根项目通过 Composer PSR-4 将 `PhpParser\` 映射到 `parser/upstream/lib/PhpParser`，以精确的 `replace` 版本满足测试工具对同一库的依赖。普通开发和发行构建直接使用仓库中的解析表，无需安装语法生成器。

已有检出如果仍在使用旧的锁文件，执行一次 `composer update nikic/php-parser`，清除原来的依赖并更新自动加载器。仓库忽略 `composer.lock`。新检出按正常流程执行 `composer install`。

`project.yml` 从镜像编译两个 Visitor 基类文件，`project-release.yml` 将运行库嵌入发行版。发行包同时提供 `licenses/php-parser/LICENSE`。语法文件、同步工具和实验代码无需进入发行版。

## 同步上游

在外部检出 PHP-Parser，核对目标发布标签和提交号。以下命令从编译器仓库根目录执行。

```sh
git -C /path/to/PHP-Parser fetch --tags
parser/tools/sync.sh /path/to/PHP-Parser v5.10.0
composer update nikic/php-parser
git diff --stat -- parser/upstream parser/UPSTREAM composer.json src/Build/AstCache.php
```

1. 同步工具读取指定标签对应的 Git 对象，包含发行压缩包中会被 `export-ignore` 排除的语法文件。私有临时索引让上游工作树保持不变。镜像已与目标一致时可以重复执行，包括首次同步还未提交的情况。替换镜像前，工具检查工作区和暂存区，遇到本地改动就会停止。
2. 工具同时更新 `UPSTREAM`、`composer.json` 的 `replace` 和 `AstCache::PARSER_VERSION`。随后用 Composer 刷新本地锁文件和自动加载元数据。检查许可证、PHP 版本要求、词法兼容层、节点接口和解析器生成工具版本。
3. 建议将 `parser/upstream/` 与 `parser/UPSTREAM` 单独提交，保留干净的上游历史。接入修改另行提交。本地语法改变 AST 结构时还需提升 `AstCache::SCHEMA_VERSION`。源码指纹随之失效。
4. 验证 Composer 自动加载、`CompilerProjectConfigurationTest`、`AstCacheTest`、`TestCoverageAnalyzerTest` 和自举发行版。检查 PHP 8.4、8.5 以及没有源码目录的发行环境。

## 扩展边界

保留原始 `PhpParser\ParserFactory` 供 PHP stub 和工具使用。TypePHP 方言在独立入口中组合词法扩展、附加产生式和专用 AST 节点。上游同步后应重新生成方言解析表，检查冲突数和源码位置。所有方言修改都留在镜像之外。语法仍在讨论，当前编译入口使用原始 PHP 语法。
