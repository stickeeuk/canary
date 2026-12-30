<?php

declare(strict_types=1);

namespace Stickee\Canary\Commands;

use Composer\InstalledVersions;
use RuntimeException;
use Stickee\Canary\ProcessRunner;
use Symfony\Component\Filesystem\Path;

final class RefactorCommand
{
    public function __construct(private readonly string $root) {}

    /** @param list<string> $arguments */
    public function run(array $arguments, bool $apply): int
    {
        $rector = InstalledVersions::getInstallPath('rector/rector') . '/bin/rector';
        $command = [PHP_BINARY, $rector, 'process'];
        $runner = new ProcessRunner($this->root);
        $separator = array_search('--', $arguments, true);
        $options = $separator === false ? $arguments : array_slice($arguments, 0, $separator);

        $readOnlyOptions = ['--dry-run', '--help', '--version'];
        $hasShortReadOnlyOption = preg_grep('/^-[nvqhV]*[nhV][nvqhV]*$/D', $options) !== [];
        if (!$apply || array_intersect($options, $readOnlyOptions) !== [] || $hasShortReadOnlyOption) {
            $mode = $apply ? [] : ['--dry-run'];

            return $runner->run([...$command, ...$mode, ...$arguments]);
        }

        [$outputFormat, $options] = $this->extractOutputFormat($options);
        $paths = $separator === false ? [] : array_slice($arguments, $separator);
        [$status, $output, $errorOutput] = $runner->capture([...$command, '--output-format=json', ...$options, ...$paths]);

        // Rector can print bootstrap output before its JSON report or exit early without a report.
        if (preg_match('/\{\s*"totals"\s*:/', $output, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            fwrite($status === 0 ? STDOUT : STDERR, $output);
            if ($status !== 0 && $output === '' && $errorOutput === '') {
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

        $analyse = new AnalyseCommand($this->root);
        foreach (array_chunk($files, 100) as $batch) {
            $status = $analyse->run(['--', ...$batch], apply: true, outputToStderr: $jsonOutput) ?: $status;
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
            throw new RuntimeException('Use --output-format=console or --output-format=json with canary refactor --apply.');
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
}
