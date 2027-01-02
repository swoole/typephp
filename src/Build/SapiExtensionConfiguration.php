<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Build;

final class SapiExtensionConfiguration
{
    /** Extensions compiled unconditionally by php-src. */
    private const array CORE_EXTENSIONS = [
        'core', 'date', 'hash', 'json', 'pcre', 'random', 'reflection', 'spl', 'standard',
    ];

    private const string EXTENSION_DEPENDENCY_PATTERN = '/PHP_ADD_EXTENSION_DEP\s*\(\s*\[?([A-Za-z0-9_-]+)\]?\s*,\s*\[?([A-Za-z0-9_-]+)\]?\s*(?:,\s*\[?(true|false)\]?\s*)?\)/i';

    /** Whether php-src always compiles the extension into the runtime. */
    public static function isCoreExtension(string $extension): bool
    {
        return in_array($extension, self::CORE_EXTENSIONS, true);
    }

    /**
     * Drop the extensions that php-src always builds. Normalized names are
     * expected; callers use this before resolving anything through PECL, since
     * these names have no `ext/` directory to match.
     *
     * @param list<string> $extensions
     * @return list<string>
     */
    public static function withoutCoreExtensions(array $extensions): array
    {
        return array_values(array_filter(
            $extensions,
            static fn (string $extension): bool => !self::isCoreExtension($extension),
        ));
    }

    /**
     * @param list<string> $extensions
     * @return list<string>
     */
    public static function configureOptions(
        string $phpSourceDirectory,
        array $extensions,
        bool $requiresThreads = false,
    ): array {
        $options = [];
        $pending = SapiExtensionRequirements::merge($extensions);
        $visited = [];
        for ($index = 0; $index < count($pending); $index++) {
            $extension = $pending[$index];
            if (isset($visited[$extension])) {
                continue;
            }
            $visited[$extension] = true;
            if (self::isCoreExtension($extension)) {
                continue;
            }
            if ($extension === 'opcache') {
                $options[] = '--enable-opcache';
                continue;
            }
            $directory = $phpSourceDirectory . '/ext/' . str_replace('-', '_', $extension);
            if (!is_dir($directory)) {
                throw new \RuntimeException("PHP extension `{$extension}` is not bundled with php-src and cannot be linked into the SAPI runtime");
            }
            $configuration = self::readConfiguration($directory);
            $switches = self::parseConfigureSwitches($configuration);
            $configureOption = self::findConfigureOption($switches, $extension);
            // An extension directory without a configure switch is part of the
            // core build and needs no extra argument.
            if ($configureOption !== null) {
                $options[] = $configureOption['option'];
            }
            $enabledSwitches = [];
            if ($configureOption !== null) {
                $enabledSwitches[$configureOption['name']] = true;
            }
            if ($requiresThreads && $extension === 'swoole') {
                if (($switches['swoole-thread']['option'] ?? null) !== '--enable-swoole-thread') {
                    throw new \RuntimeException('std::thread() requires Swoole with --enable-swoole-thread support');
                }
                $options[] = '--enable-swoole-thread';
                $enabledSwitches['swoole-thread'] = true;
            }
            $switchValues = self::configureSwitchValues($switches, $enabledSwitches);
            foreach (self::requiredDependencies($configuration, $extension, $switchValues) as $dependency) {
                $pending[] = $dependency;
            }
        }
        return array_values(array_unique($options));
    }

    private static function readConfiguration(string $directory): string
    {
        $contents = '';
        foreach (array_unique([
            $directory . '/config0.m4',
            $directory . '/config.m4',
            ...(glob($directory . '/config*.m4') ?: []),
        ]) as $file) {
            if (!is_file($file)) {
                continue;
            }
            // Ignore m4 comments so disabled declarations cannot enable extensions.
            $contents .= (preg_replace('/^\s*(?:dnl\b|#).*$/m', '', (string) file_get_contents($file)) ?? '') . "\n";
        }
        return $contents;
    }

    /**
     * @return array<string, array{variable:string, default:string, option:string}>
     */
    private static function parseConfigureSwitches(string $configuration): array
    {
        $switches = [];
        if (preg_match_all('/\bPHP_ARG_(ENABLE|WITH)\s*\(/i', $configuration, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        foreach ($matches as $match) {
            $macro = strtoupper($match[1][0]);
            $openParenthesis = $match[0][1] + strlen($match[0][0]) - 1;
            $arguments = self::macroArguments($configuration, $openParenthesis);
            $name = self::unquoteM4($arguments[0] ?? '');
            if ($name === '' || preg_match('/^[A-Za-z0-9_-]+$/', $name) !== 1) {
                continue;
            }
            $normalized = SapiExtensionRequirements::normalize($name);
            if (isset($switches[$normalized])) {
                continue;
            }
            // PHP_ARG_ENABLE/WITH default to `no` when the fourth argument is absent.
            $default = self::unquoteM4($arguments[3] ?? '');
            if ($default === '') {
                $default = 'no';
            }
            $switches[$normalized] = [
                'variable' => 'PHP_' . strtoupper(str_replace('-', '_', $name)),
                'default' => $default,
                'option' => ($macro === 'WITH' ? '--with-' : '--enable-') . $name,
            ];
        }
        return $switches;
    }

    /** @return list<string> */
    private static function macroArguments(string $contents, int $openParenthesis): array
    {
        $arguments = [];
        $current = '';
        $length = strlen($contents);
        $parentheses = 0;
        $brackets = 0;
        for ($index = $openParenthesis + 1; $index < $length; $index++) {
            $character = $contents[$index];
            if ($brackets > 0) {
                if ($character === '[') {
                    $brackets++;
                } elseif ($character === ']') {
                    $brackets--;
                }
                $current .= $character;
                continue;
            }
            if ($character === '[') {
                $brackets++;
                $current .= $character;
                continue;
            }
            if ($character === '(') {
                $parentheses++;
                $current .= $character;
                continue;
            }
            if ($character === ')') {
                if ($parentheses === 0) {
                    $arguments[] = trim($current);
                    return $arguments;
                }
                $parentheses--;
                $current .= $character;
                continue;
            }
            if ($character === ',' && $parentheses === 0) {
                $arguments[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $character;
        }
        return $arguments;
    }

    private static function unquoteM4(string $value): string
    {
        $value = trim($value);
        while (strlen($value) >= 2) {
            $first = $value[0];
            $last = $value[strlen($value) - 1];
            if (($first === '[' && $last === ']')
                || ($first === '"' && $last === '"')
                || ($first === "'" && $last === "'")
            ) {
                $value = trim(substr($value, 1, -1));
                continue;
            }
            break;
        }
        return $value;
    }

    /**
     * @param array<string, array{variable:string, default:string, option:string}> $switches
     * @return array{name:string, option:string}|null
     */
    private static function findConfigureOption(array $switches, string $extension): ?array
    {
        if (!isset($switches[$extension])) {
            return null;
        }
        return [
            'name' => $extension,
            'option' => $switches[$extension]['option'],
        ];
    }

    /**
     * @param array<string, array{variable:string, default:string, option:string}> $switches
     * @param array<string, true> $enabledSwitches
     * @return array<string, string>
     */
    private static function configureSwitchValues(array $switches, array $enabledSwitches): array
    {
        $values = [];
        foreach ($switches as $name => $switch) {
            $values[$switch['variable']] = isset($enabledSwitches[$name]) ? 'yes' : $switch['default'];
        }
        return $values;
    }

    /**
     * @param array<string, string> $switchValues
     * @return list<string>
     */
    private static function requiredDependencies(string $configuration, string $extension, array $switchValues): array
    {
        $lines = preg_split('/\R/', $configuration, -1, PREG_SPLIT_OFFSET_CAPTURE);
        $lineStates = [];
        $frames = [];
        if (is_array($lines)) {
            foreach ($lines as $line) {
                self::updateConditionalFrames($line[0], $switchValues, $frames);
                $lineStates[$line[1]] = self::conditionIsDefinitelyFalse($frames);
            }
        }
        if (preg_match_all(self::EXTENSION_DEPENDENCY_PATTERN, $configuration, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $dependencies = [];
        foreach ($matches as $match) {
            if (self::offsetIsDefinitelyInactive($lineStates, $match[0][1])) {
                continue;
            }
            if (SapiExtensionRequirements::normalize($match[1][0]) !== $extension) {
                continue;
            }
            if (strtolower($match[3][0] ?? 'false') === 'true') {
                continue;
            }
            $dependencies[] = SapiExtensionRequirements::normalize($match[2][0]);
        }
        return $dependencies;
    }

    /**
     * @param array<int, bool> $lineStates
     */
    private static function offsetIsDefinitelyInactive(array $lineStates, int $offset): bool
    {
        $inactive = false;
        foreach ($lineStates as $lineOffset => $state) {
            if ($lineOffset > $offset) {
                break;
            }
            $inactive = $state;
        }
        return $inactive;
    }

    /**
     * @param array<string, string> $switchValues
     * @param list<array{active:bool|null, taken:bool, unknown:bool}> $frames
     */
    private static function updateConditionalFrames(string $line, array $switchValues, array &$frames): void
    {
        $trimmed = ltrim($line);
        if ($trimmed === '') {
            return;
        }
        if (preg_match('/^fi(?:\s|$|\))/', $trimmed) === 1) {
            array_pop($frames);
            return;
        }
        if (preg_match('/^else(?:\s|$)/', $trimmed) === 1) {
            if ($frames === []) {
                return;
            }
            $last = count($frames) - 1;
            $frames[$last] = self::elseFrame($frames[$last]);
            return;
        }
        $condition = self::matchConditionalLine($trimmed, 'elif');
        if ($condition !== null) {
            if ($frames === []) {
                return;
            }
            $last = count($frames) - 1;
            $frames[$last] = self::elifFrame(
                $frames[$last],
                self::evaluateCondition($condition, $switchValues),
            );
            return;
        }
        $condition = self::matchConditionalLine($trimmed, 'if');
        if ($condition !== null) {
            $active = self::evaluateCondition($condition, $switchValues);
            $frames[] = [
                'active' => $active,
                'taken' => $active === true,
                'unknown' => $active === null,
            ];
        }
    }

    private static function matchConditionalLine(string $line, string $keyword): ?string
    {
        if (preg_match('/^' . $keyword . '\s+(.+?);\s*then\b/', $line, $match) === 1
            || preg_match('/^' . $keyword . '\s+(.+?)\s+then\b/', $line, $match) === 1
        ) {
            return $match[1];
        }
        return null;
    }

    /**
     * @param array{active:bool|null, taken:bool, unknown:bool} $frame
     * @return array{active:bool|null, taken:bool, unknown:bool}
     */
    private static function elifFrame(array $frame, ?bool $active): array
    {
        if ($frame['taken']) {
            $branch = false;
        } elseif ($frame['unknown']) {
            $branch = null;
        } else {
            $branch = $active;
        }
        return [
            'active' => $branch,
            'taken' => $frame['taken'] || $branch === true,
            'unknown' => $frame['unknown'] || $branch === null,
        ];
    }

    /**
     * @param array{active:bool|null, taken:bool, unknown:bool} $frame
     * @return array{active:bool|null, taken:bool, unknown:bool}
     */
    private static function elseFrame(array $frame): array
    {
        return [
            'active' => $frame['taken'] ? false : ($frame['unknown'] ? null : true),
            'taken' => true,
            'unknown' => $frame['unknown'],
        ];
    }

    /**
     * @param list<array{active:bool|null, taken:bool, unknown:bool}> $frames
     */
    private static function conditionIsDefinitelyFalse(array $frames): bool
    {
        foreach ($frames as $frame) {
            if ($frame['active'] === false) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, string> $switchValues */
    private static function evaluateCondition(string $condition, array $switchValues): ?bool
    {
        $orGroups = preg_split('/\s*\|\|\s*/', trim($condition));
        if (!is_array($orGroups)) {
            return null;
        }
        $unknown = false;
        foreach ($orGroups as $orGroup) {
            $andClauses = preg_split('/\s*&&\s*/', $orGroup);
            if (!is_array($andClauses)) {
                return null;
            }
            $andResult = true;
            $andUnknown = false;
            foreach ($andClauses as $clause) {
                $result = self::evaluateConditionClause($clause, $switchValues);
                if ($result === false) {
                    $andResult = false;
                    break;
                }
                if ($result === null) {
                    $andUnknown = true;
                }
            }
            if ($andResult === false) {
                continue;
            }
            if ($andUnknown) {
                $unknown = true;
                continue;
            }
            return true;
        }
        return $unknown ? null : false;
    }

    /** @param array<string, string> $switchValues */
    private static function evaluateConditionClause(string $clause, array $switchValues): ?bool
    {
        $clause = trim($clause);
        if (preg_match('/^test\s+(.+)$/s', $clause, $match) === 1) {
            $clause = trim($match[1]);
        }
        if (str_starts_with($clause, '[') && str_ends_with($clause, ']')) {
            $clause = trim(substr($clause, 1, -1));
        }
        if ($clause === '') {
            return null;
        }
        if (preg_match('/^-(n|z)\s+["\']?\$\{?(PHP_[A-Za-z0-9_]+)\}?["\']?$/', $clause, $match) === 1) {
            $value = $switchValues[$match[2]] ?? null;
            if ($value === null) {
                return null;
            }
            return $match[1] === 'n' ? $value !== '' : $value === '';
        }
        if (preg_match('/^(["\']?)\$\{?(PHP_[A-Za-z0-9_]+)\}?\1\s*(=|==|!=)\s*(.+)$/', $clause, $match) === 1) {
            $value = $switchValues[$match[2]] ?? null;
            if ($value === null) {
                return null;
            }
            $expected = trim($match[4]);
            if (strlen($expected) >= 2) {
                $first = $expected[0];
                $last = $expected[strlen($expected) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $expected = substr($expected, 1, -1);
                }
            }
            $equal = $value === $expected;
            return in_array($match[3], ['=', '=='], true) ? $equal : !$equal;
        }
        if (preg_match('/^["\']?\$\{?(PHP_[A-Za-z0-9_]+)\}?["\']?$/', $clause, $match) === 1) {
            $value = $switchValues[$match[1]] ?? null;
            return $value === null ? null : $value !== '';
        }
        return null;
    }
}
