<?php

declare(strict_types=1);

namespace Stickee\Canary;

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;
use Rector\Config\RectorConfig;
use Rector\Configuration\RectorConfigBuilder;
use RectorLaravel\Set\LaravelSetList;
use SplFileInfo;
use Stickee\PhpCsFixerConfig\Factory;
use Stickee\PhpCsFixerConfig\RuleSet\Php83;
use Symfony\Component\Filesystem\Path;

final class ToolConfig
{
    /** @param list<string> $paths */
    public static function fixer(string $root, array $paths, string $vendor, array $overrideRules = []): Config
    {
        $vendor = Path::makeAbsolute($vendor, $root);
        $finder = Finder::create()
            ->filter(static fn (SplFileInfo $file): bool => !Path::isBasePath($vendor, $file->getPathname()), true);

        foreach ($paths as $path) {
            $path = Path::makeAbsolute($path, $root);
            if (is_dir($path)) {
                $finder->in($path);
            } elseif (is_file($path)) {
                $finder->append([$path]);
            }
        }

        return Factory::fromRuleSet(new Php83(), $overrideRules)
            ->setFinder($finder)
            ->setCacheFile($root . '/.php-cs-fixer.cache')
            ->setParallelConfig(ParallelConfigFactory::detect());
    }

    /** @param list<string> $paths */
    public static function rector(string $root, array $paths, string $vendor, bool $laravel): RectorConfigBuilder
    {
        $config = RectorConfig::configure()
            ->withPaths(array_map(static fn (string $path): string => Path::makeAbsolute($path, $root), $paths))
            ->withPhpSets()
            ->withPreparedSets(
                deadCode: true,
                codeQuality: true,
                codingStyle: true,
                typeDeclarations: true,
            )
            ->withSkip([Path::makeAbsolute($vendor, $root)]);

        if ($laravel) {
            $config->withSets([LaravelSetList::LARAVEL_CODE_QUALITY])
                ->withComposerBased(laravel: true);
        }

        return $config;
    }

    /** @param list<class-string> $rules */
    public static function withRectorSkips(array $rules, callable $config): callable
    {
        if ($config instanceof RectorConfigBuilder) {
            return $config->withSkip($rules);
        }

        return static function (RectorConfig $rector) use ($config, $rules): void {
            $config($rector);
            $rector->skip($rules);
        };
    }
}
