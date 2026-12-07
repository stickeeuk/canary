<p align="center" style="padding:1rem">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset=".github/images/logo-yellow.png" width="500">
      <source media="(prefers-color-scheme: light)" srcset=".github/images/logo-dark.png" width="500">
      <img alt="Stickee Canary" src=".github/images/logo-dark.png" width="500">
    </picture>
</p>

<p align="center">
    <img src="https://img.shields.io/github/contributors/stickeeuk/canary" alt="Contributors">
    <a href="https://packagist.org/packages/stickee/canary"><img src="https://img.shields.io/packagist/dt/stickee/canary" alt="Total Downloads"></a>
    <a href="https://packagist.org/packages/stickee/canary"><img src="https://img.shields.io/packagist/l/stickee/canary" alt="License"></a>
    <a href="https://packagist.org/packages/stickee/canary"><img src="https://img.shields.io/packagist/v/stickee/canary" alt="Latest Stable Version"></a>
    <a href="https://packagist.org/packages/stickee/canary"><img src="https://img.shields.io/packagist/dependency-v/stickee/canary/php" alt="PHP Version"></a>
</p>

# Introduction

**Canary** provides **linting** and **static analysis** for stickee Laravel projects.

It includes:

- [PHP CS Fixer](https://github.com/FriendsOfPHP/PHP-CS-Fixer) with Stickee's coding standards
- [Larastan](https://github.com/larastan/larastan) for static analysis
- [Rector](https://github.com/rectorphp/rector) for automated refactoring

## Installation

### Composer

```bash
composer require --dev stickee/canary

# Add scripts to composer.json
composer config --json scripts.analyse "vendor/bin/phpstan analyse -c phpstan.dist.neon"
composer config --json scripts.analyze "composer analyse"
composer config --json scripts.fix "vendor/bin/php-cs-fixer fix --config .php-cs-fixer.php"
composer config --json scripts.improve "vendor/bin/rector"
composer config --json scripts.suggest "vendor/bin/rector --dry-run"
```

### Config

```bash
cp vendor/stickee/canary/dist/.php-cs-fixer.php .
cp vendor/stickee/canary/dist/phpstan.dist.neon .
cp vendor/stickee/canary/dist/phpstan.ci.neon .
cp vendor/stickee/canary/dist/rector.php .
```

You should commit these config files.

### .gitignore

```bash
if grep -q '.php-cs-fixer.cache' .gitignore;
then
    echo ".gitignore contains .php-cs-fixer.cache";
else
    echo "Adding .php-cs-fixer.cache to .gitignore";
    echo ".php-cs-fixer.cache" >> .gitignore;
    echo "Done";
fi
```

## Usage

Canary provides a unified package that brings together powerful linting and static analysis tools that we make heavy use of at stickee.

### Tools

### `analyse`

[PHPStan](https://github.com/nunomaduro/larastan)

```bash
composer analyse
# or vendor/bin/phpstan analyse -c phpstan.dist.neon
```

This command will perform static-analysis of your whole project.

It _could_ be run as part of a `pre-commit` hook.

### `fix`

[PHP CS Fixer](https://github.com/PHP-CS-Fixer/PHP-CS-Fixer)

```bash
composer fix
# or vendor/bin/php-cs-fixer fix --config .php-cs-fixer.php
```

This command will attempt to fix minor code style issues.

It _can_ be run against a single file.

It _could_ be run against staged files as part of a `pre-commit` hook.

### `improve`

[Rector](https://github.com/rectorphp/rector)

```bash
composer improve
# or vendor/bin/rector
```

This command will refactor your code in an attempt to improve it.

Any `improve`d code **must** be checked before committing.

It _can_ be run against a single file.

It should **not** be run as part of a `pre-commit` hook.

### `suggest`

[Rector](https://github.com/rectorphp/rector) in `--dry-run` mode

```bash
composer suggest
# or vendor/bin/rector --dry-run
```

This command will suggest improvements as diffs in the terminal.

## Contributions

Contributions are welcome!

Improvements to any of the amalgamated open source tools should be directed towards their respective repositories.

## License

Canary is open source software licensed under the [MIT license](https://opensource.org/licenses/MIT).
