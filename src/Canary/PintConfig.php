<?php

declare(strict_types=1);

namespace Stickee\Canary;

use PhpCsFixer\RuleSet\RuleSet;
use RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Filesystem\Path;

final class PintConfig
{
    public const DEFAULT_FILE = __DIR__ . '/../../dist/pint.json';
    public const DIST_CONFIG = 'pint.dist.json';
    public const LOCAL_CONFIG = 'pint.json';

    public function __construct(private readonly string $root) {}

    public function defaultPath(): string
    {
        foreach ([self::LOCAL_CONFIG, self::DIST_CONFIG] as $name) {
            $path = Path::join($this->root, $name);
            if (is_file($path)) {
                return $path;
            }
        }

        return self::DEFAULT_FILE;
    }

    /** @return array<string, mixed> */
    public function load(ArgvInput $input): array
    {
        if ($input->hasParameterOption('--no-config', true)) {
            return [];
        }

        $option = $input->getParameterOption('--config', null, true);
        $path = $option !== null ? Path::makeAbsolute($option, $this->root) : $this->defaultPath();
        if (str_starts_with($path, 'http://')) {
            throw new RuntimeException('Pint configs must use HTTPS for remote URLs.');
        }

        if (!is_file($path) && !str_starts_with($path, 'https://')) {
            return [];
        }

        $config = $this->read($path);
        if (isset($config['extend'])) {
            $base = $this->read(Path::join(dirname($path), $config['extend']));
            if (isset($base['extend'])) {
                throw new RuntimeException('Pint configuration cannot extend from more than one file.');
            }
            $config = array_replace_recursive($base, $config);
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>|null
     */
    public function keepQualifiedPhpdoc(ArgvInput $input, array $config): ?array
    {
        $preset = $input->getParameterOption('--preset', null, true) ?: ($config['preset'] ?? 'laravel');
        $rule = 'fully_qualified_strict_types';
        $default = match ($preset) {
            'laravel' => ['import_symbols' => true],
            'symfony' => true,
            default => false,
        };
        $rules = new RuleSet([$rule => $default, ...($config['rules'] ?? [])]);
        $options = $rules->getRules()[$rule] ?? false;
        if ($options === false || (is_array($options) && ($options['phpdoc_tags'] ?? null) === [])) {
            return null;
        }

        // Keep Pint's import settings while giving the custom fixer control of PHPDoc types.
        $config['rules'][$rule] = array_replace(is_array($options) ? $options : [], ['phpdoc_tags' => []]);
        unset($config['extend']);

        return $config;
    }

    /** @return array<string, mixed> */
    private function read(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Could not read Pint config {$path}.");
        }

        return json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    }
}
