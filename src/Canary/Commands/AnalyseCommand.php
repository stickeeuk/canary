<?php

declare(strict_types=1);

namespace Stickee\Canary\Commands;

use Composer\InstalledVersions;
use PhpCsFixer\Config;
use PhpCsFixer\Console\ConfigurationResolver;
use PhpCsFixer\ToolInfo;
use RuntimeException;
use Stickee\Canary\ProcessRunner;

final class AnalyseCommand
{
    public function __construct(private readonly string $root) {}

    /** @param list<string> $arguments */
    public function run(array $arguments, bool $apply, bool $outputToStderr = false): int
    {
        $pint = InstalledVersions::getInstallPath('laravel/pint') . '/builds/pint';
        $command = $apply ? [PHP_BINARY, $pint] : [PHP_BINARY, $pint, '--test'];
        $runner = new ProcessRunner($this->root);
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
