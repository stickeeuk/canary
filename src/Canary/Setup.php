<?php

declare(strict_types=1);

namespace Stickee\Canary;

use Composer\InstalledVersions;
use PHPStan\ExtensionInstaller\GeneratedConfig;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

final class Setup
{
    private const PHPSTAN_DEFAULT = 'phpstan.dist.neon';
    private const RECTOR_DEFAULT = 'rector.dist.php';

    // Match PHPStan's discovery order among distribution configs.
    private const PHPSTAN_DIST_CONFIGS = [
        '.phpstan.neon.dist', 'phpstan.neon.dist', '.phpstan.dist.neon', self::PHPSTAN_DEFAULT,
    ];

    private const LOCAL_CONFIGS = [
        'phpstan.neon', '.phpstan.neon', 'rector.php', PintConfig::LOCAL_CONFIG,
    ];

    private const LEGACY_CONFIGS = [
        '.php_cs', '.php_cs.dist', '.php-cs-fixer.php', '.php-cs-fixer.dist.php',
        'phpstan-laravel.neon', 'phpstan-rules.neon',
        'canary.json', 'canary.yml', 'canary.yaml', '.canary.json', '.canary.yml', '.canary.yaml',
    ];

    private const SCRIPTS = [
        'analyse' => 'canary analyse',
        'analyse:apply' => 'canary analyse --apply',
        'analyze' => '@analyse',
        'analyze:apply' => '@analyse:apply',
        'refactor' => 'canary refactor',
        'refactor:apply' => 'canary refactor --apply',
    ];

    private const LEGACY_SCRIPTS = ['fix', 'suggest', 'improve'];

    private readonly string $manifest;
    private readonly string $vendor;

    public function __construct(private readonly string $root, string $vendor)
    {
        $this->manifest = Path::makeAbsolute(getenv('COMPOSER') ?: 'composer.json', $root);
        $this->vendor = $this->relativeToProject($vendor);
    }

    public function run(?string $mode, bool $force = false, bool $clean = false): void
    {
        $project = $this->readManifest();
        $force = $force || $clean;
        $requirements = ($project['require'] ?? []) + ($project['require-dev'] ?? []);
        $hasBootstrap = is_file($this->root . '/bootstrap/app.php');
        $laravel = match ($mode) {
            '--phpstan' => false,
            '--larastan' => true,
            default => $this->isLaravel($project, $requirements),
        };

        if ($laravel) {
            $this->installLaravelTools($requirements, $hasBootstrap);
            $project = $this->readManifest();
        }

        $sourcePaths = $hasBootstrap && $laravel && is_dir($this->root . '/app')
            ? ['app']
            : $this->projectPaths($this->autoloadPaths($project['autoload'] ?? []) ?: ['src', 'lib', 'app']);
        $sourcePaths = $sourcePaths ?: ['.'];

        $phpstan = $clean ? self::PHPSTAN_DEFAULT : ($this->existingConfig(self::PHPSTAN_DIST_CONFIGS) ?? self::PHPSTAN_DEFAULT);
        if ($this->existingConfig([$phpstan]) === null || $force) {
            $this->writeConfig($phpstan, $this->phpstanConfig($sourcePaths, $laravel), $force);
        }

        $ci = $this->readFile(dirname(__DIR__, 2) . '/dist/phpstan.ci.neon');
        $this->writeConfig('phpstan.ci.neon', str_replace(self::PHPSTAN_DEFAULT, $phpstan, $ci), $force);

        if ($this->existingConfig([PintConfig::DIST_CONFIG]) === null || $force) {
            $pintPaths = $this->projectPaths([
                ...$sourcePaths,
                ...$this->autoloadPaths($project['autoload-dev'] ?? []),
                'config',
                'routes',
                'tests',
            ]);
            $this->writeConfig(PintConfig::DIST_CONFIG, $this->pintConfig($pintPaths), $force);
        }
        $this->writeConfig(self::RECTOR_DEFAULT, $this->rectorConfig($sourcePaths, $laravel), $force);
        $this->ignoreLocalConfigs();

        foreach (self::SCRIPTS as $name => $command) {
            $this->composer(['config', "scripts.$name", $command]);
        }

        foreach (self::LEGACY_SCRIPTS as $name) {
            if (array_key_exists($name, $project['scripts'] ?? [])) {
                $this->composer(['config', '--unset', "scripts.$name"]);
            }
        }

        if ($clean) {
            $this->cleanLegacyConfigs();
        }

        $analyser = $laravel ? 'Larastan' : 'PHPStan';
        fwrite(STDOUT, "Canary setup complete. Run composer analyse for Pint and $analyser or composer refactor for Rector. Use composer analyse:apply or composer refactor:apply to apply changes.\n");
    }

    private function readManifest(): array
    {
        if (!is_file($this->manifest)) {
            throw new RuntimeException('Run canary init from the project directory containing composer.json.');
        }

        $project = json_decode($this->readFile($this->manifest), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($project)) {
            throw new RuntimeException('The project composer.json must contain a JSON object.');
        }

        return $project;
    }

    private function isLaravel(array $project, array $requirements): bool
    {
        if (isset($project['extra']['laravel']) || is_file($this->root . '/artisan')) {
            return true;
        }

        foreach (array_keys($requirements) as $package) {
            if (str_starts_with($package, 'illuminate/') || in_array($package, [
                'laravel/framework', 'larastan/larastan', 'orchestra/testbench', 'orchestra/testbench-core',
            ], true)) {
                return true;
            }
        }

        return InstalledVersions::isInstalled('laravel/framework');
    }

    private function installLaravelTools(array $requirements, bool $hasBootstrap): void
    {
        $tools = [
            'larastan/larastan' => '^3.10',
            'driftingly/rector-laravel' => '^2.6.1',
        ];
        if (!$hasBootstrap) {
            $tools['orchestra/testbench'] = '^9.12 || ^10.1 || ^11.0';
        }

        $packages = [];
        foreach (array_diff_key($tools, $requirements) as $package => $constraint) {
            $packages[] = "$package:$constraint";
        }
        if ($packages !== []) {
            $this->composer(['require', '--dev', '--with-dependencies', '--no-progress', ...$packages]);
            return;
        }

        // Composer may have saved the requirements before a previous install failed.
        foreach (array_keys($tools) as $package) {
            $path = InstalledVersions::isInstalled($package) ? InstalledVersions::getInstallPath($package) : null;
            if ($path === null || !is_dir($path)) {
                $this->composer(['install', '--no-progress']);
                return;
            }
        }
    }

    /** @return list<string> */
    private function autoloadPaths(array $autoload): array
    {
        $paths = [...($autoload['classmap'] ?? []), ...($autoload['files'] ?? [])];
        foreach (['psr-4', 'psr-0'] as $standard) {
            foreach ($autoload[$standard] ?? [] as $directories) {
                array_push($paths, ...(array) $directories);
            }
        }

        return $paths;
    }

    /**
     * @param list<string> $paths
     *  @return list<string>
     */
    private function projectPaths(array $paths): array
    {
        $projectPaths = [];
        $vendor = Path::makeAbsolute($this->vendor, $this->root);

        foreach ($paths as $path) {
            $absolute = realpath(Path::makeAbsolute($path, $this->root));
            if ($absolute !== false && Path::isBasePath($this->root, $absolute) && !Path::isBasePath($vendor, $absolute)) {
                $projectPaths[] = Path::makeRelative($absolute, $this->root) ?: '.';
            }
        }

        return in_array('.', $projectPaths, true) ? ['.'] : array_values(array_unique($projectPaths));
    }

    private function phpstanConfig(array $paths, bool $laravel): string
    {
        $canary = InstalledVersions::getInstallPath('stickee/canary') ?? dirname(__DIR__, 2);
        $canary = $this->relativeToProject($canary);
        $includes = [Path::join($canary, 'dist/phpstan-rules.neon')];
        $extensions = [
            'ekino/phpstan-banned-code' => 'extension.neon',
            'phpstan/phpstan-deprecation-rules' => 'rules.neon',
            'phpstan/phpstan-mockery' => 'extension.neon',
        ];
        if ($laravel) {
            $includes[] = Path::join($canary, 'dist/phpstan-laravel.neon');
            $extensions = ['larastan/larastan' => 'extension.neon'] + $extensions;
            if (is_file(Path::makeAbsolute("$this->vendor/nesbot/carbon/extension.neon", $this->root))) {
                $extensions['nesbot/carbon'] = 'extension.neon';
            }
        }

        $installed = class_exists(GeneratedConfig::class) ? GeneratedConfig::EXTENSIONS : [];
        foreach (array_diff_key($extensions, $installed) as $package => $file) {
            $includes[] = "$this->vendor/$package/$file";
        }

        $config = "includes:\n" . $this->neonList($includes) . "parameters:\n    paths:\n" . $this->neonList($paths, 8);
        if (Path::isBasePath($this->root, Path::makeAbsolute($this->vendor, $this->root))) {
            $config .= "    excludePaths:\n        analyse:\n" . $this->neonList([$this->vendor], 12);
        }

        return $config;
    }

    private function relativeToProject(string $path): string
    {
        return Path::getRoot($path) === Path::getRoot($this->root)
            ? (Path::makeRelative($path, $this->root) ?: '.')
            : Path::canonicalize($path);
    }

    private function neonList(array $paths, int $indent = 4): string
    {
        $list = '';
        foreach ($paths as $path) {
            $list .= str_repeat(' ', $indent) . '- ' . json_encode($path, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        }

        return $list;
    }

    /** @param list<string> $paths */
    private function pintConfig(array $paths): string
    {
        $config = json_decode($this->readFile(PintConfig::DEFAULT_FILE), true, flags: JSON_THROW_ON_ERROR);
        $isDirectory = fn (string $path): bool => is_dir(Path::join($this->root, $path));
        $directories = array_values(array_filter($paths, $isDirectory));
        $customVendor = $this->vendor !== 'vendor' && $this->vendor !== '.'
            && Path::isBasePath($this->root, Path::makeAbsolute($this->vendor, $this->root));

        if ($directories === $paths && !$customVendor) {
            $config['in'] = $directories;
        } else {
            // Pint's "in" accepts directories. Filter relative to the root when Composer also lists individual files.
            $config['in'] = ['.'];
            if ($paths !== ['.']) {
                $allowed = array_map(static fn (string $path): string => preg_quote($path, '~') . ($isDirectory($path) ? '/' : '\z'), $paths);
                $config['notPath'] = ['~\A(?!(?:' . implode('|', $allowed) . '))~'];
            }
            if ($customVendor) {
                $config['exclude'] = [$this->vendor];
            }
        }

        return json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    private function rectorConfig(array $paths, bool $laravel): string
    {
        $paths = $this->phpList($paths);
        $vendor = var_export($this->vendor, true);
        $laravel = var_export($laravel, true);

        return <<<PHP
            <?php

            declare(strict_types=1);

            use Stickee\Canary\ToolConfig;

            return ToolConfig::rector(__DIR__, $paths, $vendor, $laravel);

            PHP;
    }

    private function phpList(array $paths): string
    {
        return '[' . implode(', ', array_map(static fn (string $path): string => var_export($path, true), $paths)) . ']';
    }

    private function existingConfig(array $names): ?string
    {
        foreach ($names as $name) {
            if (file_exists($this->root . "/$name") || is_link($this->root . "/$name")) {
                return $name;
            }
        }

        return null;
    }

    private function writeConfig(string $name, string $contents, bool $force): void
    {
        $exists = $this->existingConfig([$name]) !== null;
        if ($exists && !$force) {
            return;
        }

        $path = $this->root . "/$name";
        if (is_dir($path) && !is_link($path)) {
            throw new RuntimeException("Cannot overwrite the directory $name with a config file.");
        }

        $filesystem = new Filesystem();
        $temporary = $filesystem->tempnam($this->root, '.canary-');
        try {
            if (file_put_contents($temporary, $contents) !== strlen($contents)) {
                throw new RuntimeException("Could not write $name.");
            }

            $permissions = is_file($path) && !is_link($path) ? fileperms($path) : false;
            $filesystem->chmod($temporary, $permissions === false ? 0o666 & ~umask() : $permissions & 0o777);
            if (!$force && $this->existingConfig([$name]) !== null) {
                return;
            }

            // Replace the config itself even if it is a link to another file.
            $filesystem->rename($temporary, $path, true);
        } finally {
            $filesystem->remove($temporary);
        }

        $action = $exists ? 'Overwrote' : 'Created';
        fwrite(STDOUT, "$action $name.\n");
    }

    private function cleanLegacyConfigs(): void
    {
        $phpstan = array_diff(self::PHPSTAN_DIST_CONFIGS, [self::PHPSTAN_DEFAULT]);
        foreach ([...$phpstan, ...self::LOCAL_CONFIGS, ...self::LEGACY_CONFIGS] as $name) {
            $path = $this->root . "/$name";
            if (is_file($path) || is_link($path)) {
                $this->removeConfig($name);
            }
        }

        $this->cleanLegacyWorkflows();
    }

    private function ignoreLocalConfigs(): void
    {
        $path = $this->root . '/.gitignore';
        $contents = is_file($path) ? $this->readFile($path) : '';
        $lines = preg_split('/\R/', $contents);
        $patterns = array_map(static fn (string $name): string => "/$name", self::LOCAL_CONFIGS);
        $missing = array_diff($patterns, $lines);
        if ($missing === []) {
            return;
        }

        $newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $prefix = $contents === '' || str_ends_with($contents, "\n") ? '' : $newline;
        (new Filesystem())->appendToFile($path, $prefix . implode($newline, $missing) . $newline);
    }

    private function cleanLegacyWorkflows(): void
    {
        $directory = '.github/workflows';
        if (is_link($this->root . '/.github') || is_link($this->root . "/$directory")) {
            return;
        }

        foreach (['canary', 'php', 'phpstan', 'php-cs-fixer', 'rector'] as $workflow) {
            foreach (['yml', 'yaml'] as $extension) {
                $name = "$directory/$workflow.$extension";
                $path = $this->root . "/$name";
                if (is_file($path) || is_link($path)) {
                    $this->removeConfig($name);
                }
            }
        }
    }

    private function removeConfig(string $name): void
    {
        // Unlink the file itself, including config symlinks.
        if (!unlink($this->root . "/$name")) {
            throw new RuntimeException("Could not remove $name.");
        }

        fwrite(STDOUT, "Removed $name.\n");
    }

    private function readFile(string $path): string
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Could not read $path.");
        }

        return $contents;
    }

    private function composer(array $arguments): void
    {
        $composer = getenv('COMPOSER_BINARY') ?: 'composer';
        $process = new Process([$composer, '--no-interaction', ...$arguments], $this->root);
        $process->setTimeout(null);
        $status = $process->run(static function (string $type, string $output): void {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $output);
        });
        if ($status !== 0) {
            throw new RuntimeException("Composer {$arguments[0]} failed with exit code $status.");
        }
    }
}
