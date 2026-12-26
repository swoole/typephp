<?php

namespace TypePhp\Build;

/** Split complete code-generation entities, never lexically parse C++ bodies. */
trait TranslationUnitSplitTrait
{
    private const SPLIT_GROUP_BYTES = 384 * 1024;

    private bool $splitTranslationUnitsEnabled = false;
    /** @var list<string> */
    private array $generatedMethodBodies = [];

    protected function getSplitTranslationUnits(string $source): array
    {
        $primary = $this->getCppFile($source);
        $manifest = $this->splitTranslationUnitManifestPath($primary);
        $legacy = $primary . '.parts.json';
        if (is_file($legacy)) {
            $contents = file_get_contents($legacy);
            if (!is_file($manifest) && is_string($contents) && $contents !== '[]') {
                $this->writeFile($manifest, $contents);
            }
            unlink($legacy);
        }
        $parts = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : [];
        if (!is_array($parts)) {
            return [];
        }
        // A manifest is disposable cache data, not authority to read/delete
        // arbitrary paths supplied by a damaged or edited cache file.
        return array_values(array_filter($parts, static fn($part): bool => is_string($part)
            && preg_match('/^' . preg_quote($primary, '/') . '\\.part-[0-9]+\\.cc$/D', $part) === 1));
    }

    private function splitTranslationUnitManifestPath(string $primary): string
    {
        return $this->getBuildDir() . '/cache/parts/' . hash('sha256', $primary) . '.json';
    }

    private function splitLargeTranslationUnit(string $code, string $primary, bool $force): string
    {
        $oldParts = $this->getSplitTranslationUnits($this->file);
        $parts = [];
        if ($this->splitTranslationUnitsEnabled && strlen($code) >= 2 * 1024 * 1024) {
            $groups = [];
            $group = '';
            $primaryHelpers = 0;
            $remaining = '';
            $offset = 0;
            foreach ($this->generatedMethodBodies as $body) {
                // Thousands of small methods and Zend wrappers can together be
                // much larger than the methods already moved into parts.
                $length = strlen($body);
                if ($length < 8192 && $primaryHelpers + $length <= self::SPLIT_GROUP_BYTES) {
                    $primaryHelpers += $length;
                    continue;
                }
                // Entities are recorded in emission order. Copy the gaps once
                // instead of rebuilding the whole translation unit per method.
                $position = strpos($code, $body, $offset);
                if ($position === false) {
                    continue;
                }
                $remaining .= substr($code, $offset, $position - $offset);
                $offset = $position + $length;
                if ($group !== '' && strlen($group) + $length + 1 > self::SPLIT_GROUP_BYTES) {
                    $groups[] = $group;
                    $group = '';
                }
                $group .= $body . "\n";
            }
            $code = $remaining . substr($code, $offset);
            if ($group !== '') {
                $groups[] = $group;
            }
            $includes = $this->genIncludeHeaderFiles();
            foreach ($groups as $index => $body) {
                $data = '';
                foreach ($this->constData as $name => $value) {
                    if (str_contains($body, $name)) {
                        $data .= 'static const unsigned char ' . $name . '[] = {' . $value . "};\n";
                    }
                }
                $part = $primary . '.part-' . $index . '.cc';
                $this->save($includes . $data . "\n" . $body, $part, $force);
                $this->registerGeneratedProjectSource($part);
                $parts[] = $part;
            }
        }
        $manifest = $this->splitTranslationUnitManifestPath($primary);
        if ($parts !== []) {
            $this->writeFile($manifest, json_encode($parts, JSON_THROW_ON_ERROR));
        } elseif (is_file($manifest)) {
            unlink($manifest);
        }
        foreach (array_diff($oldParts, $parts) as $obsolete) {
            foreach ([$obsolete, $this->getObjectFile($obsolete),
                $this->getMiscObjectCacheMetadataFile($this->getObjectFile($obsolete))] as $artifact) {
                if (is_file($artifact)) {
                    unlink($artifact);
                }
            }
        }
        return $code;
    }
}
