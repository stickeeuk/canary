<?php

declare(strict_types=1);

namespace Stickee\Canary\Commands;

use Composer\InstalledVersions;
use RuntimeException;
use Stickee\Canary\PhpdocFormatter;
use Stickee\Canary\PhpstanBaseline;
use Stickee\Canary\PintConfig;
use Stickee\Canary\ProcessRunner;
use Symfony\Component\Console\Input\ArgvInput;

final class AnalyseCommand
{
    public function __construct(private readonly string $root) {}

    /** @param list<string> $arguments */
    public function run(array $arguments, bool $apply, bool $outputToStderr = false): int
    {
        $runner = new ProcessRunner($this->root);
        $phpstan = InstalledVersions::getInstallPath('phpstan/phpstan') . '/phpstan';
        $command = [PHP_BINARY, $phpstan, 'analyse'];

        $separator = array_search('--', $arguments, true);
        $options = $separator === false ? $arguments : array_slice($arguments, 0, $separator);
        if (in_array('--ignore-all', $options, true)) {
            if ($apply || $arguments !== ['--ignore-all']) {
                throw new RuntimeException('Use --ignore-all on its own to baseline the paths in your PHPStan config.');
            }

            $baselineStatus = (new PhpstanBaseline($this->root))->generate($runner, $command);
            $input = new ArgvInput(['canary']);
            $config = (new PintConfig($this->root))->load($input);
            $phpdocStatus = (new PhpdocFormatter($this->root))->run($runner, $input, $config, [], false, $outputToStderr);

            return $baselineStatus ?: $phpdocStatus;
        }

        $paths = $this->analysisPaths($arguments);
        if ($paths === null) {
            return $this->runPint($runner, $arguments, $apply, $outputToStderr);
        }

        // Pint's Git filters take precedence over positional paths.
        if ($paths !== [] && (new ArgvInput(['canary', ...$arguments]))->hasParameterOption(['--dirty', '--diff'], true)) {
            throw new RuntimeException('Pass explicit paths or use --dirty or --diff without paths.');
        }

        $pathArguments = $paths === [] ? [] : ['--', ...$paths];
        $fixStatus = $apply && $this->allowsPhpstanFixes($arguments)
            ? $this->applyPhpstanFixes($runner, [...$command, '--fix', '--no-ansi', '--no-progress', ...$pathArguments], $outputToStderr)
            : 0;

        $formatStatus = $this->runFormatters($runner, $arguments, $paths, $apply, $outputToStderr);

        if ($fixStatus !== 0) {
            return $fixStatus;
        }

        $phpstanStatus = $runner->run([...$command, ...$pathArguments], $outputToStderr);

        return $phpstanStatus ?: $formatStatus;
    }

    /** @param list<string> $arguments */
    public function format(array $arguments, bool $outputToStderr = false): int
    {
        return $this->runFormatters(new ProcessRunner($this->root), $arguments, $this->analysisPaths($arguments), true, $outputToStderr);
    }

    /**
     * @param list<string> $arguments
     * @param list<string>|null $paths
     */
    private function runFormatters(ProcessRunner $runner, array $arguments, ?array $paths, bool $apply, bool $outputToStderr): int
    {
        if ($paths === null) {
            return $this->runPint($runner, $arguments, $apply, $outputToStderr);
        }

        $input = new ArgvInput(['canary', ...$arguments]);
        $pint = new PintConfig($this->root);
        $config = $pint->load($input);
        // Expand PHPDoc names before Pint so it can clean up imports that become unused.
        $phpdocStatus = (new PhpdocFormatter($this->root))->run(
            $runner,
            $input,
            $config,
            $paths,
            $apply,
            $outputToStderr || $input->hasParameterOption('--format', true),
        );

        $pintStatus = $this->runPint($runner, $arguments, $apply, $outputToStderr, $pint->keepQualifiedPhpdoc($input, $config));

        return $pintStatus ?: $phpdocStatus;
    }

    /** @param list<string> $command */
    private function applyPhpstanFixes(ProcessRunner $runner, array $command, bool $outputToStderr): int
    {
        [$status, $output] = $runner->capture($command);

        // PHPStan exits with 1 when there is nothing to fix, including on clean projects.
        if ($status === 1 && trim($output) === '[ERROR] No fixable errors found') {
            return 0;
        }

        fwrite($outputToStderr ? STDERR : STDOUT, $output);

        return $status;
    }

    /** @param list<string> $arguments */
    private function allowsPhpstanFixes(array $arguments): bool
    {
        $separator = array_search('--', $arguments, true);
        $options = $separator === false ? $arguments : array_slice($arguments, 0, $separator);

        // Pint's Git filters do not constrain PHPStan's edits.
        return preg_grep('/^--(?:test$|bail$|dirty$|diff(?:=|$))/', $options) === [];
    }

    /**
     * @param list<string> $arguments
     * @param array<string, mixed>|null $phpdocConfig
     */
    private function runPint(ProcessRunner $runner, array $arguments, bool $apply, bool $outputToStderr, ?array $phpdocConfig = null): int
    {
        $pint = InstalledVersions::getInstallPath('laravel/pint') . '/builds/pint';
        $command = $apply ? [PHP_BINARY, $pint] : [PHP_BINARY, $pint, '--test'];
        $readStdin = $this->usesPintStdin($arguments);

        if ($phpdocConfig === null) {
            if (!$this->usesPintConfig($arguments)) {
                $command[] = '--config=' . (new PintConfig($this->root))->defaultPath();
            }

            return $runner->run([...$command, ...$arguments], $outputToStderr, $readStdin);
        }

        $path = tempnam(sys_get_temp_dir(), 'canary-pint-');
        if ($path === false) {
            throw new RuntimeException('Could not create a temporary Pint config.');
        }

        try {
            $json = json_encode($phpdocConfig, JSON_THROW_ON_ERROR);
            if (file_put_contents($path, $json) !== strlen($json)) {
                throw new RuntimeException('Could not write the temporary Pint config.');
            }

            return $runner->run([...$command, "--config={$path}", ...$this->withoutPintConfigOptions($arguments)], $outputToStderr, $readStdin);
        } finally {
            unlink($path);
        }
    }

    /**
     * @param list<string> $arguments
     * @return list<string>
     */
    private function withoutPintConfigOptions(array $arguments): array
    {
        $forwarded = [];
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            if ($argument === '--') {
                return [...$forwarded, ...array_slice($arguments, $index)];
            }

            if ($argument === '--config') {
                $index++;
            } elseif ($argument !== '--no-config' && !str_starts_with($argument, '--config=')) {
                $forwarded[] = $argument;
            }
        }

        return $forwarded;
    }

    /**
     * @param list<string> $arguments
     * @return list<string>|null Null for Pint help, version and stdin requests.
     */
    private function analysisPaths(array $arguments): ?array
    {
        if ($this->usesPintStdin($arguments)) {
            return null;
        }

        $optionsWithValues = [
            '--cache-file', '--config', '--diff', '--env', '--format', '--max-processes',
            '--output-format', '--output-to-file', '--preset', '--stdin-filename',
        ];
        $paths = [];
        foreach ($arguments as $index => $argument) {
            if ($argument === '--') {
                return [...$paths, ...array_slice($arguments, $index + 1)];
            }

            if ($argument === '--help' || $argument === '--version' || preg_match('/^-[npqv]*[hV][hnpqvV]*$/D', $argument)) {
                return null;
            }

            if (!str_starts_with($argument, '-') && !in_array($arguments[$index - 1] ?? null, $optionsWithValues, true)) {
                $paths[] = $argument;
            }
        }

        return $paths;
    }

    /** @param list<string> $arguments */
    private function usesPintStdin(array $arguments): bool
    {
        return in_array('-', $arguments, true)
            || (new ArgvInput(['canary', ...$arguments]))->hasParameterOption('--stdin-filename', true);
    }

    /** @param list<string> $arguments */
    private function usesPintConfig(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if ($argument === '--') {
                break;
            }

            if ($argument === '--config' || $argument === '--no-config' || str_starts_with($argument, '--config=')) {
                return true;
            }
        }

        return false;
    }
}
