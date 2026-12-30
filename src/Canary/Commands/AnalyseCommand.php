<?php

declare(strict_types=1);

namespace Stickee\Canary\Commands;

use Composer\InstalledVersions;
use PhpCsFixer\Config;
use PhpCsFixer\Console\ConfigurationResolver;
use PhpCsFixer\ToolInfo;
use RuntimeException;
use Stickee\Canary\PhpstanBaseline;
use Stickee\Canary\ProcessRunner;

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

            return (new PhpstanBaseline($this->root))->generate($runner, $command);
        }

        $paths = $this->analysisPaths($arguments);
        if ($paths === null) {
            return $this->runPint($runner, $arguments, $apply, $outputToStderr);
        }

        $pathArguments = $paths === [] ? [] : ['--', ...$paths];
        $fixStatus = $apply && $this->allowsPhpstanFixes($arguments)
            ? $this->applyPhpstanFixes($runner, [...$command, '--fix', '--no-ansi', '--no-progress', ...$pathArguments], $outputToStderr)
            : 0;

        $pintStatus = $this->runPint($runner, $arguments, $apply, $outputToStderr);

        if ($fixStatus !== 0) {
            return $fixStatus;
        }

        $phpstanStatus = $runner->run([...$command, ...$pathArguments], $outputToStderr);

        return $phpstanStatus ?: $pintStatus;
    }

    /** @param list<string> $arguments */
    public function format(array $arguments, bool $outputToStderr = false): int
    {
        return $this->runPint(new ProcessRunner($this->root), $arguments, true, $outputToStderr);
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
        return preg_grep('/^--(?:test$|dirty$|diff(?:=|$))/', $options) === [];
    }

    /** @param list<string> $arguments */
    private function runPint(ProcessRunner $runner, array $arguments, bool $apply, bool $outputToStderr): int
    {
        $pint = InstalledVersions::getInstallPath('laravel/pint') . '/builds/pint';
        $command = $apply ? [PHP_BINARY, $pint] : [PHP_BINARY, $pint, '--test'];
        $readStdin = in_array('-', $arguments, true);

        if ($this->usesPintConfig($arguments)) {
            return $runner->run([...$command, ...$arguments], $outputToStderr, $readStdin);
        }

        $resolver = new ConfigurationResolver(new Config(), ['path' => []], $this->root, new ToolInfo());
        // Pint can use PHP CS Fixer's built-in rules. Registered project fixers are unavailable in Pint.
        $rules = array_filter($resolver->getRules(), static fn (string $name): bool => !str_contains($name, '/'), ARRAY_FILTER_USE_KEY);
        $config = tempnam(sys_get_temp_dir(), 'canary-pint-');

        if ($config === false) {
            throw new RuntimeException('Could not create a temporary Pint configuration.');
        }

        try {
            $json = json_encode(['preset' => 'empty', 'rules' => (object) $rules], JSON_THROW_ON_ERROR);

            if (file_put_contents($config, $json) !== strlen($json)) {
                throw new RuntimeException('Could not write the temporary Pint configuration.');
            }

            $command[] = "--config={$config}";
            if ($arguments !== []) {
                return $runner->run([...$command, ...$arguments], $outputToStderr, $readStdin);
            }

            $files = [];
            foreach ($resolver->getFinder() as $file) {
                $files[] = $file->getPathname();
            }

            $status = 0;
            foreach (array_chunk($files, 100) as $batch) {
                $result = $runner->run([...$command, '--', ...$batch], $outputToStderr);
                $status = $result ?: $status;
            }

            return $status;
        } finally {
            unlink($config);
        }
    }

    /**
     * @param list<string> $arguments
     * @return list<string>|null Null for Pint help, version and stdin requests.
     */
    private function analysisPaths(array $arguments): ?array
    {
        if (in_array('-', $arguments, true)) {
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
    private function usesPintConfig(array $arguments): bool
    {
        if (is_file($this->root . '/pint.json')
            || (!is_file($this->root . '/.php-cs-fixer.php') && !is_file($this->root . '/.php-cs-fixer.dist.php'))) {
            return true;
        }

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
