<?php

declare(strict_types=1);

namespace Stickee\Canary;

use PhpToken;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class RectorSkipList
{
    private const CALL = ' \\Stickee\\Canary\\ToolConfig::withRectorSkips([';

    /** @param list<class-string> $rules */
    public function add(string $path, array $rules): int
    {
        $config = file_get_contents($path);
        if ($config === false) {
            throw new RuntimeException("Could not read Rector config: {$path}");
        }

        [$start, $end] = $this->findReturnExpression($config);
        $newline = str_contains($config, "\r\n") ? "\r\n" : "\n";
        $entries = array_map(static fn (string $rule): string => '    \\' . $rule . '::class,' . $newline, $rules);
        $prefix = self::CALL . $newline;

        if (substr($config, $start, strlen($prefix)) === $prefix) {
            $start += strlen($prefix);
            $end = strpos($config, '],', $start);
            if ($end === false) {
                throw new RuntimeException("Could not find the end of Canary's Rector skip list in {$path}.");
            }

            $existing = substr($config, $start, $end - $start);
            $entries = array_filter($entries, static fn (string $entry): bool => !str_contains($existing, $entry));
            if ($entries === []) {
                return 0;
            }

            $updated = substr_replace($config, implode('', $entries), $end, 0);
        } else {
            $updated = substr($config, 0, $start) . $prefix . implode('', $entries) . '],'
                . substr($config, $start, $end - $start) . ')' . substr($config, $end);
        }

        PhpToken::tokenize($updated, TOKEN_PARSE);
        (new Filesystem())->dumpFile($path, $updated);

        return count($entries);
    }

    /** @return array{int, int} */
    private function findReturnExpression(string $config): array
    {
        $depth = 0;
        $start = $end = null;

        foreach (PhpToken::tokenize($config, TOKEN_PARSE) as $token) {
            if ($depth === 0 && $token->is(T_RETURN)) {
                if ($start !== null) {
                    throw new RuntimeException('Canary needs a single top-level return of the Rector configuration to add skips.');
                }

                $start = $token->pos + strlen($token->text);
            } elseif ($depth === 0 && $start !== null && $end === null && $token->is([ord(';'), T_CLOSE_TAG])) {
                $end = $token->pos;
            }

            if ($token->is([ord('('), ord('['), ord('{'), T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is([ord(')'), ord(']'), ord('}')])) {
                $depth--;
            }
        }

        if ($start === null || $end === null) {
            throw new RuntimeException('Canary needs a single top-level return of the Rector configuration to add skips.');
        }

        return [$start, $end];
    }
}
