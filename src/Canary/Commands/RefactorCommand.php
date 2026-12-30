<?php

declare(strict_types=1);

namespace Stickee\Canary\Commands;

use Composer\InstalledVersions;
use Rector\Bootstrap\CliOptionValueResolver;
use Rector\Console\ExitCode;
use RuntimeException;
use Stickee\Canary\ProcessRunner;
use Stickee\Canary\RectorSkipList;
use Symfony\Component\Filesystem\Path;

final class RefactorCommand
{
    private const MAX_IGNORE_PASSES = 5;

    public function __construct(private readonly string $root) {}

    /** @param list<string> $arguments */
    public function run(array $arguments, bool $apply): int
    {
        $rector = InstalledVersions::getInstallPath('rector/rector') . '/bin/rector';
        $command = [PHP_BINARY, $rector, 'process'];
        $runner = new ProcessRunner($this->root);
        $separator = array_search('--', $arguments, true);
        $options = $separator === false ? $arguments : array_slice($arguments, 0, $separator);
        $paths = $separator === false ? [] : array_slice($arguments, $separator);
        $ignoreAll = in_array('--ignore-all', $options, true);
        if ($ignoreAll) {
            if ($apply) {
                throw new RuntimeException('Use either --apply or --ignore-all.');
            }

            $options = array_values(array_diff($options, ['--ignore-all', '--no-diffs', '--clear-cache']));
        }

        $readOnlyOptions = $ignoreAll ? ['--help', '--version'] : ['--dry-run', '--help', '--version'];
        $shortFlags = $ignoreAll ? 'hV' : 'nhV';
        $hasShortReadOnlyOption = preg_grep('/^-[nvqhV]*[' . $shortFlags . '][nvqhV]*$/D', $options) !== [];
        if ((!$apply && !$ignoreAll) || array_intersect($options, $readOnlyOptions) !== [] || $hasShortReadOnlyOption) {
            $mode = $apply ? [] : ['--dry-run'];

            return $runner->run([...$command, ...$mode, ...$options, ...$paths]);
        }

        [$outputFormat, $options] = $this->extractOutputFormat($options);
        $jsonOutput = $outputFormat === 'json';
        $command[] = '--output-format=json';
        if ($ignoreAll) {
            return $this->ignoreAll(
                $runner,
                [...$command, '--dry-run', '--clear-cache', ...$options, ...$paths],
                $this->resolveConfig($options),
                $jsonOutput,
            );
        }

        [$status, $json, $output] = $this->captureReport($runner, [...$command, ...$options, ...$paths]);
        if ($json === null) {
            fwrite($status === 0 ? STDOUT : STDERR, $output);

            return $status;
        }

        $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $files = $report['changed_files'] ?? [];
        if (!is_array($files) || !array_is_list($files) || array_filter($files, 'is_string') !== $files) {
            throw new RuntimeException('Rector returned an invalid list of changed files.');
        }

        fwrite($jsonOutput ? STDERR : STDOUT, $output);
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
     * @param list<string> $command
     * @return array{int, ?string, string} Exit status, JSON report, and other output.
     */
    private function captureReport(ProcessRunner $runner, array $command): array
    {
        [$status, $output, $errorOutput] = $runner->capture($command);

        // Rector can print bootstrap output before its JSON report or exit early without a report.
        if (preg_match('/\{\s*"totals"\s*:/', $output, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            if ($status !== 0 && $output === '' && $errorOutput === '') {
                fwrite(STDERR, "Rector exited with status {$status} before reporting changes.\n");
            }

            return [$status, null, $output];
        }

        $offset = $matches[0][1];

        return [$status, substr($output, $offset), substr($output, 0, $offset)];
    }

    /** @param list<string> $command */
    private function ignoreAll(ProcessRunner $runner, array $command, string $config, bool $jsonOutput): int
    {
        for ($pass = 1; $pass <= self::MAX_IGNORE_PASSES; $pass++) {
            [$status, $json, $output] = $this->captureReport($runner, $command);
            fwrite($jsonOutput || ($json === null && $status !== 0) ? STDERR : STDOUT, $output);
            if ($status === ExitCode::SUCCESS || $json === null) {
                break;
            }

            $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if ($this->ignoreReportedRules($config, $report, $jsonOutput) === 0) {
                fwrite(STDERR, "Rector reported failures but no new skips could be added.\n");
                break;
            }
        }

        if ($pass > self::MAX_IGNORE_PASSES) {
            fwrite(STDERR, "Reached the five-pass limit. Run --ignore-all again to check for remaining failures.\n");
        }

        if ($jsonOutput && $json !== null) {
            fwrite(STDOUT, $json);
        } elseif ($status === ExitCode::SUCCESS) {
            // Rector can exit before reporting when every configured rule is skipped.
            fwrite(STDOUT, $jsonOutput ? "{\"totals\":{\"changed_files\":0,\"errors\":0}}\n" : "Rector dry run passed.\n");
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
            throw new RuntimeException('Use --output-format=console or --output-format=json with --apply or --ignore-all.');
        }

        return [$format, $arguments];
    }

    /** @param list<string> $options */
    private function resolveConfig(array $options): string
    {
        if (preg_grep('/^--max-changes(?:=|$)/', $options) !== []) {
            throw new RuntimeException('Remove --max-changes to collect all failing rules.');
        }

        $config = CliOptionValueResolver::resolve($options, ['--config', '-c']);
        $path = $config === null
            ? (is_file($this->root . '/rector.php') ? $this->root . '/rector.php' : $this->root . '/rector.dist.php')
            : Path::makeAbsolute($config, $this->root);
        if (!is_file($path)) {
            throw new RuntimeException("Could not find the Rector config at {$path}.");
        }

        return $path;
    }

    /** @param array<string, mixed> $report */
    private function ignoreReportedRules(string $config, array $report, bool $jsonOutput): int
    {
        $diffs = $report['file_diffs'] ?? [];
        if (count($diffs) < ($report['totals']['changed_files'] ?? 0)) {
            throw new RuntimeException('Enable Rector diffs to identify all the rules that proposed changes.');
        }

        $rules = [];
        foreach ($diffs as $diff) {
            array_push($rules, ...$diff['applied_rectors']);
        }

        foreach ($report['errors'] ?? [] as $error) {
            if (isset($error['caused_by'])) {
                $rules[] = $error['caused_by'];
            }

            if (!$jsonOutput) {
                fwrite(STDERR, "Rector: {$error['file']} {$error['message']}\n");
            }
        }

        $rules = array_values(array_unique($rules));
        sort($rules, SORT_STRING);
        foreach ($rules as $rule) {
            if (preg_match('/^[a-z_\x80-\xff][a-z0-9_\x80-\xff]*(?:\\\\[a-z_\x80-\xff][a-z0-9_\x80-\xff]*)*$/iD', $rule) !== 1) {
                throw new RuntimeException('Rector reported an invalid rule class name.');
            }
        }

        $count = $rules === [] ? 0 : (new RectorSkipList())->add($config, $rules);
        fwrite($jsonOutput ? STDERR : STDOUT, sprintf("Added %d Rector %s to the skip list in %s.\n", $count, $count === 1 ? 'rule' : 'rules', $config));

        return $count;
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
