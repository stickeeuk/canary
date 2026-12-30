<?php

declare(strict_types=1);

namespace Stickee\Canary;

use AdamWojs\PhpCsFixerPhpdocForceFQCN\Fixer\Phpdoc\ForceFQCNFixer;
use Composer\InstalledVersions;
use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Filesystem\Path;

final class PhpdocFormatter
{
    public function __construct(private readonly string $root) {}

    /**
     * @param array<string, mixed> $pintConfig
     * @param list<string> $paths
     */
    public function run(ProcessRunner $runner, ArgvInput $input, array $pintConfig, array $paths, bool $apply, bool $outputToStderr = false): int
    {
        $dirty = $input->hasParameterOption('--dirty', true);
        $branch = $dirty ? null : $input->getParameterOption('--diff', null, true);
        $changed = $dirty || $branch
            ? $this->changedFiles($runner, $branch ?: null)
            : null;
        if ($changed === []) {
            return 0;
        }

        $scope = array_map(static fn (mixed $value): array => array_values((array) $value),
            array_intersect_key($pintConfig, array_flip(['in', 'exclude', 'notName', 'notPath'])) + ['in' => []]);
        if ($paths !== [] && $changed === null) {
            $scope = $this->explicitScope($paths);
            if ($scope['in'] === [] && $scope['files'] === []) {
                return 0;
            }
        }
        $config = tempnam(sys_get_temp_dir(), 'canary-phpdoc-');
        if ($config === false) {
            throw new RuntimeException('Could not create a temporary PHPDoc fixer config.');
        }

        try {
            $arguments = implode(', ', array_map(static fn (mixed $value): string => var_export($value, true), [$this->root, $scope, $changed]));
            $contents = "<?php\nreturn \\Stickee\\Canary\\PhpdocFormatter::config({$arguments});\n";
            if (file_put_contents($config, $contents) !== strlen($contents)) {
                throw new RuntimeException('Could not write the temporary PHPDoc fixer config.');
            }

            $fixer = InstalledVersions::getInstallPath('friendsofphp/php-cs-fixer') . '/php-cs-fixer';
            $command = [PHP_BINARY, $fixer, 'fix', "--config={$config}", '--show-progress=none', '--verbose'];
            if (!$apply || $input->hasParameterOption(['--test', '--bail'], true)) {
                $command[] = '--dry-run';
            }
            if ($input->hasParameterOption('--bail', true)) {
                $command[] = '--stop-on-violation';
            }
            if ($input->hasParameterOption(['--quiet', '-q', '--silent'], true)) {
                $command[] = '--quiet';
            }

            return $runner->run($command, $outputToStderr);
        } finally {
            unlink($config);
        }
    }

    /**
     * @param array<string, mixed> $scope
     * @param list<string>|null $changed
     */
    public static function config(string $root, array $scope, ?array $changed): Config
    {
        $directories = $scope['in'] ?: (isset($scope['files']) ? [] : ['.']);
        $finder = Finder::create()
            ->exclude(['bootstrap/cache', 'build', 'node_modules', 'storage', ...($scope['exclude'] ?? [])])
            ->notName(['*.blade.php', '_ide_helper_actions.php', '_ide_helper_models.php', '_ide_helper.php', '.phpstorm.meta.php', ...($scope['notName'] ?? [])])
            ->notPath($scope['notPath'] ?? [])
            ->ignoreDotFiles(true);

        foreach ($directories as $directory) {
            $finder->in(Path::makeAbsolute($directory, $root));
        }
        if (isset($scope['files'])) {
            $finder->append($scope['files']);
        }

        if ($changed !== null) {
            $files = array_fill_keys($changed, true);
            $finder->filter(static fn (SplFileInfo $file): bool => isset($files[Path::makeRelative($file->getPathname(), $root)]));
        }

        // Pint cannot register this fixer. Runtime PHPDoc readers may use the written name for class lookup.
        // Negation spacing already runs in Pint, so this pass only runs the PHPDoc rule.
        $fixer = new ForceFQCNFixer();

        return (new Config('Canary PHPDoc'))
            ->setFinder($finder)
            ->setUsingCache(false)
            ->registerCustomFixers([$fixer])
            ->setRules([$fixer->getName() => true]);
    }

    /**
     * @param list<string> $paths
     * @return array{in: list<string>, files: list<string>}
     */
    private function explicitScope(array $paths): array
    {
        $directories = $files = [];
        foreach ($paths as $path) {
            $absolute = Path::makeAbsolute($path, $this->root);
            if (is_dir($absolute)) {
                $directories[] = $absolute;
            } elseif (is_file($absolute) && str_ends_with($absolute, '.php') && !str_ends_with($absolute, '.blade.php')) {
                $files[] = $absolute;
            }
        }

        return ['in' => $directories, 'files' => $files];
    }

    /** @return list<string> */
    private function changedFiles(ProcessRunner $runner, ?string $branch): array
    {
        $diff = ['git', 'diff', '--relative', '--name-only', '--diff-filter=ACMRT', '-z'];
        $commands = [
            [...$diff, '--cached', '--', '.'],
            [...$diff, '--', '.'],
            ['git', 'ls-files', '--others', '--exclude-standard', '-z', '--', '.'],
        ];
        if ($branch !== null) {
            array_unshift($commands, [...$diff, '--end-of-options', "{$branch}...HEAD", '--', '.']);
        }

        $files = [];
        foreach ($commands as $command) {
            [$status, $output] = $runner->capture($command);
            if ($status !== 0) {
                throw new RuntimeException('Could not determine the PHPDoc fixer paths from Git.');
            }
            array_push($files, ...explode("\0", $output));
        }

        return array_values(array_unique(array_filter($files, static fn (string $file): bool => $file !== '')));
    }
}
