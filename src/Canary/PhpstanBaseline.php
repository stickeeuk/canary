<?php

declare(strict_types=1);

namespace Stickee\Canary;

use PHPStan\Command\CommandHelper;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\DependencyInjection\LoaderFactory;
use PHPStan\DependencyInjection\NeonAdapter;
use PHPStan\File\FileHelper;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Throwable;

final class PhpstanBaseline
{
    private const FILENAME = 'phpstan-baseline.neon';
    private const MAX_IGNORE_PASSES = 5;

    public function __construct(private readonly string $root) {}

    /** @param list<string> $command */
    public function generate(ProcessRunner $runner, array $command): int
    {
        $config = CommandHelper::findDiscoverableConfigFile($this->root);
        if ($config === null) {
            throw new RuntimeException('Run canary init to set up a PHPStan config before using --ignore-all.');
        }

        $command[] = "--configuration={$config}";
        $baseline = Path::join($this->root, self::FILENAME);
        $included = $this->includedBaseline($config, $baseline);
        $previous = is_file($baseline) ? $this->readFile($baseline) : null;

        for ($pass = 1; $pass <= self::MAX_IGNORE_PASSES; $pass++) {
            $status = $included === null
                ? $this->registerBaseline($runner, $command, $config, $baseline)
                : $this->writeBaseline($runner, $command, $included);
            if ($status !== 0) {
                return $status;
            }
            $included ??= $baseline;

            $status = $runner->run($command);
            if ($status === 0) {
                return 0;
            }

            $current = $this->readFile($baseline);
            if ($current === $previous) {
                fwrite(STDERR, "PHPStan still reports errors and the baseline is unchanged.\n");

                return $status;
            }
            $previous = $current;
        }

        fwrite(STDERR, "PHPStan still reports errors after five baseline passes.\n");

        return $status;
    }

    private function includedBaseline(string $config, string $baseline): ?string
    {
        $existing = realpath($baseline);
        if ($existing === false) {
            return null;
        }

        $container = new ContainerFactory($this->root);
        $loader = (new LoaderFactory(new FileHelper($this->root), $container->rootDirectory, $this->root, null, []))->createLoader();
        $loader->load($config);
        foreach ($loader->getDependencies() as $dependency) {
            if (realpath($dependency) === $existing) {
                return Path::canonicalize($dependency);
            }
        }

        return null;
    }

    /** @param list<string> $command */
    private function writeBaseline(ProcessRunner $runner, array $command, string $path): int
    {
        return $runner->run([...$command, "--generate-baseline={$path}", '--allow-empty-baseline']);
    }

    /** @param list<string> $command */
    private function registerBaseline(ProcessRunner $runner, array $command, string $config, string $baseline): int
    {
        $contents = $this->readFile($config);
        $previousBaseline = file_exists($baseline) || is_link($baseline) ? $this->readFile($baseline) : null;

        $adapter = new NeonAdapter([]);
        $expected = $adapter->load($config);
        $updated = $this->withInclude($contents, array_key_exists('includes', $expected));
        $expected['includes'] = [self::FILENAME, ...($expected['includes'] ?? [])];

        $filesystem = new Filesystem();
        $draft = $filesystem->tempnam($this->root, '.canary-config-', '.neon');
        try {
            $filesystem->dumpFile($draft, $updated);
            if ($adapter->load($draft) != $expected) {
                throw new RuntimeException("Could not add the baseline without changing other settings in {$config}.");
            }
        } finally {
            $filesystem->remove($draft);
        }

        $temporary = $filesystem->tempnam($this->root, '.canary-baseline-', '.neon');
        try {
            if ($previousBaseline !== null) {
                $filesystem->dumpFile($temporary, $previousBaseline);
            }

            $status = $this->writeBaseline($runner, $command, $temporary);
            if ($status !== 0) {
                return $status;
            }

            if ($this->readFile($config) !== $contents) {
                throw new RuntimeException("PHPStan config {$config} changed while generating the baseline.");
            }

            if ($previousBaseline === null) {
                $filesystem->chmod($temporary, 0o666 & ~umask());
                $filesystem->rename($temporary, $baseline);
            } else {
                if ($this->readFile($baseline) !== $previousBaseline) {
                    throw new RuntimeException("PHPStan baseline {$baseline} changed while regenerating it.");
                }

                $filesystem->dumpFile($baseline, $this->readFile($temporary));
            }

            try {
                $filesystem->dumpFile($config, $updated);
            } catch (Throwable $error) {
                if ($previousBaseline === null) {
                    $filesystem->remove($baseline);
                } else {
                    $filesystem->dumpFile($baseline, $previousBaseline);
                }

                throw $error;
            }
        } finally {
            $filesystem->remove($temporary);
        }

        fwrite(STDOUT, 'Included ' . self::FILENAME . ' in ' . basename($config) . ".\n");

        return 0;
    }

    private function readFile(string $path): string
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Could not read {$path}.");
        }

        return $contents;
    }

    private function withInclude(string $contents, bool $hasIncludes): string
    {
        $newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        if (!$hasIncludes) {
            if (preg_match('/\A(?:[ \t]*(?:#[^\r\n]*)?\r?\n)*[ \t]*\{/', $contents, $opening)) {
                return substr_replace($contents, 'includes: [' . self::FILENAME . '], ', strlen($opening[0]), 0);
            }

            return rtrim($contents, "\r\n") . $newline . $newline . 'includes:' . $newline . '    - ' . self::FILENAME . $newline;
        }

        if (!preg_match('/^(?:includes|"includes"|\'includes\')[ \t]*[:=][ \t]*|[,{][ \t\r\n]*(?:includes|"includes"|\'includes\')[ \t]*[:=][ \t]*/m', $contents, $match, PREG_OFFSET_CAPTURE)) {
            throw new RuntimeException('Could not locate the PHPStan includes section.');
        }

        $offset = $match[0][1] + strlen($match[0][0]);
        if (($contents[$offset] ?? '') === '[') {
            return substr_replace($contents, self::FILENAME . ', ', $offset + 1, 0);
        }

        $end = strpos($contents, "\n", $offset);
        $end = $end === false ? strlen($contents) : $end + 1;
        if (preg_match('/^[ \t]*(?:#[^\r\n]*)?[\r\n]*$/D', substr($contents, $offset, $end - $offset)) !== 1) {
            throw new RuntimeException('Could not add the baseline to the PHPStan includes section.');
        }

        preg_match('/\A(?:[ \t]*(?:#[^\r\n]*)?\r?\n)*([ \t]+)-[ \t]/', substr($contents, $end), $indent);
        $entry = ($end === strlen($contents) && !str_ends_with($contents, "\n") ? $newline : '')
            . ($indent[1] ?? '    ') . '- ' . self::FILENAME . $newline;

        return substr_replace($contents, $entry, $end, 0);
    }
}
