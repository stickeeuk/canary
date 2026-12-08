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

# Stickee Canary

Canary bundles Stickee's coding standards, static analysis, and refactoring rules for PHP libraries and Laravel projects.

## Installation

Run these commands from the directory containing your project's `composer.json`.

```bash
composer require --dev stickee/canary
composer exec -- canary init
```

Canary uses Larastan for Laravel apps and packages. It detects Laravel from `artisan`, Laravel package metadata, an installed Laravel framework, or direct Composer dependencies on Illuminate, Larastan, or Testbench. Setup adds Larastan and Rector's Laravel rules as development dependencies where needed. Laravel packages without an app bootstrap use Orchestra Testbench to boot Laravel for analysis.

Other projects use PHPStan. For a standalone library that uses individual Illuminate components, run `composer exec -- canary init --phpstan` to select PHPStan explicitly. Use `--larastan` to select Larastan explicitly.

Setup adds missing Composer scripts and creates `phpstan.dist.neon`, `phpstan.ci.neon`, `.php-cs-fixer.php`, and `rector.php` as needed. It also adds the PHP CS Fixer cache to `.gitignore`. Existing scripts and config files are kept when you rerun setup. Commit the changes in your project.

Run `composer exec -- canary init --force` to regenerate the tool configs and replace local edits. Canary uses the existing filenames it detects for PHPStan and PHP CS Fixer. Existing Composer scripts are kept, and `.gitignore` is updated only to add the cache entry if needed.

## Usage

| Command | What it does |
| --- | --- |
| `composer analyse` or `composer analyze` | Run PHPStan with the project's analysis configuration. |
| `composer fix` | Apply Stickee's PHP CS Fixer rules. |
| `composer suggest` | Show Rector's proposed changes. |
| `composer improve` | Apply Rector's changes. |

To run a tool on a specific file, use a command such as `composer fix -- src/Example.php` or `composer suggest -- src/Example.php`. To use the GitHub Actions output format, run `composer analyse -- --configuration=phpstan.ci.neon`.

Canary uses the production autoload paths in a package's `composer.json` to find its source files. Laravel apps with an `app` directory use that directory for analysis and refactoring. The PHP CS Fixer config also includes development autoload paths and existing `config`, `routes`, and `tests` directories. Edit the generated configurations to change the paths or rules for your project.

## Contributions

Contributions are welcome!

Improvements to any of the amalgamated open source tools should be directed towards their respective repositories.

## License

Canary is open source software licensed under the [MIT license](https://opensource.org/licenses/MIT).
