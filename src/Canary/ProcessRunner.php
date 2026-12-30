<?php

declare(strict_types=1);

namespace Stickee\Canary;

use Symfony\Component\Process\Process;

final class ProcessRunner
{
    public function __construct(private readonly string $root) {}

    /** @param list<string> $command */
    public function run(array $command, bool $outputToStderr = false, bool $readStdin = false): int
    {
        [$status] = $this->execute($command, $outputToStderr ? STDERR : STDOUT, $readStdin);

        return $status;
    }

    /**
     * @param list<string> $command
     * @return array{int, string, string} Exit status, stdout, and stderr.
     */
    public function capture(array $command): array
    {
        [$status, $process] = $this->execute($command, null);

        return [$status, $process->getOutput(), $process->getErrorOutput()];
    }

    /**
     * @param list<string> $command
     * @param resource|null $stdout
     * @return array{int, Process}
     */
    private function execute(array $command, mixed $stdout, bool $readStdin = false): array
    {
        $process = new Process($command, $this->root);
        $process->setTimeout(null);

        if ($readStdin && defined('STDIN')) {
            $process->setInput(STDIN);
        }

        $status = $process->run(static function (string $type, string $output) use ($stdout): void {
            $stream = $type === Process::ERR ? STDERR : $stdout;
            if ($stream !== null) {
                fwrite($stream, $output);
            }
        });

        return [$status, $process];
    }
}
