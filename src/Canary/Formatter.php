<?php

declare(strict_types=1);

namespace Stickee\Canary;

use Composer\InstalledVersions;
use PhpCsFixer\Config;
use PhpCsFixer\Console\ConfigurationResolver;
use PhpCsFixer\ToolInfo;
use RuntimeException;
use Symfony\Component\Process\Process;

final class Formatter
{
    public function __construct(private readonly string $root) {}

    /** @param list<string> $arguments */
    public function run(array $arguments, bool $check, bool $outputToStderr = false): int
    {
        $pint = InstalledVersions::getInstallPath('laravel/pint') . '/builds/pint';
        $command = $check ? [PHP_BINARY, $pint, '--test'] : [PHP_BINARY, $pint];

        if ($this->usesPintConfig($arguments)) {
            return $this->runProcess([...$command, ...$arguments], $outputToStderr);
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
                return $this->runProcess([...$command, ...$arguments], $outputToStderr);
            }

            $files = [];
            foreach ($resolver->getFinder() as $file) {
                $files[] = $file->getPathname();
            }

            $status = 0;
            foreach (array_chunk($files, 100) as $batch) {
                $result = $this->runProcess([...$command, '--', ...$batch], $outputToStderr);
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

    /** @param list<string> $command */
    private function runProcess(array $command, bool $outputToStderr): int
    {
        $process = new Process($command, $this->root);
        $process->setTimeout(null);

        if (defined('STDIN') && in_array('-', $command, true)) {
            $process->setInput(STDIN);
        }

        return $process->run(static function (string $type, string $output) use ($outputToStderr): void {
            fwrite($type === Process::ERR || $outputToStderr ? STDERR : STDOUT, $output);
        });
    }
}
