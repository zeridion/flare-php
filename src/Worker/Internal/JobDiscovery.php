<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

use Zeridion\Flare\Worker\FlareJob;

/**
 * Best-effort discovery of `#[FlareJob]`-attributed classes for the CLI shim.
 *
 * The runtime itself never scans — jobs are registered explicitly. This helper
 * only exists so `bin/flare-work` can take a directory of job classes (already
 * autoloadable) and find which of the currently-declared classes carry the
 * attribute. Pass already-loaded class names in real apps; the directory walk
 * is a convenience for the starter.
 *
 * @internal
 */
final class JobDiscovery
{
    /**
     * Return every already-declared class that carries the {@see FlareJob}
     * attribute.
     *
     * @return list<class-string>
     */
    public static function fromDeclaredClasses(): array
    {
        $found = [];
        foreach (get_declared_classes() as $class) {
            if (self::hasAttribute($class)) {
                $found[] = $class;
            }
        }
        return $found;
    }

    /**
     * Require every `*.php` under $dir (so its classes are declared), then
     * return the declared classes that carry the attribute.
     *
     * @return list<class-string>
     */
    public static function fromDirectory(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                require_once $file->getPathname();
            }
        }
        return self::fromDeclaredClasses();
    }

    private static function hasAttribute(string $class): bool
    {
        try {
            $reflection = new \ReflectionClass($class);
        } catch (\ReflectionException) {
            return false;
        }
        return $reflection->getAttributes(FlareJob::class) !== [];
    }
}
