<?php

declare(strict_types=1);

namespace Stickee\Canary;

use Composer\InstalledVersions;
use RuntimeException;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

final class Rector
{
    public function __construct(private readonly string $root) {}

    /** @param list<string> $arguments */
    public function run(array $arguments, bool $suggest): int
    {
        $rector = InstalledVersions::getInstallPath('rector/rector') . '/bin/rector';
        $command = [PHP_BINARY, $rector, 'process'];
        $separator = array_search('--', $arguments, true);
        $options = $separator === false ? $arguments : array_slice($arguments, 0, $separator);

        $readOnlyOptions = ['--dry-run', '--help', '--version'];
        $hasShortReadOnlyOption = preg_grep('/^-[nvqhV]*[nhV][nvqhV]*$/D', $options) !== [];
        if ($suggest || array_intersect($options, $readOnlyOptions) !== [] || $hasShortReadOnlyOption) {
            $mode = $suggest ? ['--dry-run'] : [];

            return $this->process([...$command, ...$mode, ...$arguments])->run(
                static function (string $type, string $output): void {
                    fwrite($type === Process::ERR ? STDERR : STDOUT, $output);
                },
            );
        }

        [$outputFormat, $options] = $this->extractOutputFormat($options);
        $paths = $separator === false ? [] : array_slice($arguments, $separator);
        $process = $this->process([...$command, '--output-format=json', ...$options, ...$paths]);
        $status = $process->run(static function (string $type, string $output): void {
            if ($type === Process::ERR) {
                fwrite(STDERR, $output);
            }
        });

        $output = $process->getOutput();
        // Rector can print bootstrap output before its JSON report or exit early without a report.
        if (preg_match('/\{\s*"totals"\s*:/', $output, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            fwrite($status === 0 ? STDOUT : STDERR, $output);
            if ($status !== 0 && $output === '' && $process->getErrorOutput() === '') {
                fwrite(STDERR, "Rector exited with status {$status} before reporting changes.\n");
            }

            return $status;
        }

        $offset = $matches[0][1];
        $json = substr($output, $offset);
        $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $files = $report['changed_files'] ?? [];
        if (!is_array($files) || !array_is_list($files) || array_filter($files, 'is_string') !== $files) {
            throw new RuntimeException('Rector returned an invalid list of changed files.');
        }

        $jsonOutput = $outputFormat === 'json';
        fwrite($jsonOutput ? STDERR : STDOUT, substr($output, 0, $offset));

        if ($jsonOutput) {
            fwrite(STDOUT, $json);
        } else {
            $this->showReport($report, count($files), $status);
        }

        // An empty path list would make Pint run across the project.
        if ($status !== 0 || $files === []) {
            return $status;
        }

        $files = array_map(function (string $file): string {
            $path = realpath(Path::makeAbsolute($file, $this->root));
            if ($path === false || !is_file($path)) {
                throw new RuntimeException("Rector reported a path that does not point to a file: {$file}");
            }

            return $path;
        }, $files);

        $formatter = new Formatter($this->root);
        foreach (array_chunk($files, 100) as $batch) {
            $status = $formatter->run(['--', ...$batch], false, $jsonOutput) ?: $status;
        }

        return $status;
    }

    /**
     * @param list<string> $options
     * @return array{string, list<string>}
     */
    private function extractOutputFormat(array $options): array
    {
        $format = 'console';
        $arguments = [];
        for ($index = 0; $index < count($options); $index++) {
            $option = $options[$index];
            if ($option === '--output-format') {
                $format = $options[++$index] ?? '';
            } elseif (str_starts_with($option, '--output-format=')) {
                $format = substr($option, strlen('--output-format='));
            } else {
                $arguments[] = $option;
            }
        }

        if (!in_array($format, ['console', 'json'], true)) {
            throw new RuntimeException('Use --output-format=console or --output-format=json with canary improve.');
        }

        return [$format, $arguments];
    }

    /** @param array<string, mixed> $report */
    private function showReport(array $report, int $count, int $status): void
    {
        foreach ($report['file_diffs'] ?? [] as $diff) {
            fwrite(STDOUT, "{$diff['file']}\n{$diff['diff']}\n");
        }

        foreach ($report['errors'] ?? [] as $error) {
            fwrite(STDERR, "Rector: {$error['file']} {$error['message']}\n");
        }

        if ($status === 0) {
            fwrite(STDOUT, sprintf("Rector changed %d %s.\n", $count, $count === 1 ? 'file' : 'files'));
        }
    }

    /** @param list<string> $command */
    private function process(array $command): Process
    {
        return (new Process($command, $this->root))->setTimeout(null);
    }
}
