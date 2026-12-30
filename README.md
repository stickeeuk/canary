<p align="center" style="padding:1rem">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset=".github/images/logo-yellow.png" width="500">
      <source media="(prefers-color-scheme: light)" srcset=".github/images/logo-dark.png" width="500">
      <img alt="Stickee Canary" src=".github/images/logo-dark.png" width="500">
    </picture>
</p>

# Stickee Canary

Canary bundles Stickee's coding standards, static analysis, and refactoring rules for PHP libraries and Laravel projects.

## Installation

Run these commands from the directory containing your project's `composer.json`.

```bash
composer require --dev stickee/canary
composer exec -- canary init --force
```

Canary uses Larastan for Laravel apps and packages. It detects Laravel from `artisan`, Laravel package metadata, an installed Laravel framework, or direct Composer dependencies on Illuminate, Larastan, or Testbench. Setup adds Larastan and Rector's Laravel rules as development dependencies where needed. Laravel packages without an app bootstrap use Orchestra Testbench to boot Laravel for analysis.

Other projects use PHPStan. For a standalone library that uses individual Illuminate components, run `composer exec -- canary init --phpstan` to select PHPStan explicitly. Use `--larastan` to select Larastan explicitly.

Every run of `canary init` sets `analyse`, `analyze`, `analyse:apply`, `analyze:apply`, `refactor`, and `refactor:apply` in `composer.json`, replacing any existing definitions for those scripts. It removes the old Canary defaults for `fix`, `suggest`, and `improve`. Setup creates `phpstan.dist.neon`, `phpstan.ci.neon`, `.php-cs-fixer.dist.php`, and `rector.dist.php` as needed and adds the PHP CS Fixer cache to `.gitignore`. Commit the changes in your project.

Run `composer exec -- canary init --force` to regenerate the tool configs and replace local edits.
Canary uses the existing filenames it detects for PHPStan, PHP CS Fixer, and Rector.

## Usage

| Command | What it does |
| --- | --- |
| `composer analyse` or `composer analyze` | Check code style with Pint and run PHPStan, with Larastan when enabled in the project's PHPStan config. |
| `composer analyse:apply` or `composer analyze:apply` | Apply available PHPStan and Larastan fixes, format with Pint, and report remaining static-analysis errors. |
| `composer analyse -- --ignore-all` | Baseline existing PHPStan and Larastan findings and recheck static analysis. |
| `composer refactor` | Show Rector's proposed changes without editing source files. |
| `composer refactor:apply` | Apply Rector's changes and run Pint on the files Rector changed. |
| `composer refactor -- --ignore-all` | Add reported rules to the config's global skip list and repeat the dry run until it passes, up to five passes. |

Use `composer refactor -- --ignore-all` when adding Canary's refactor check to CI for an existing project. Commit the updated Rector config so you can enable the check immediately while deferring existing findings. Then remove one rule from the skip list at a time, fix its findings, and commit the changes to turn that rule back on in CI.

Use `composer analyse -- --ignore-all` to generate or refresh `phpstan-baseline.neon` for all paths in the project's PHPStan config. Canary includes the baseline in that config and reruns static analysis. It repeats up to five times while the baseline keeps changing. Findings that PHPStan cannot put in a baseline still fail the check. Commit the baseline and config to defer current findings while continuing to check for new ones. [PHPStan baselines](https://phpstan.org/user-guide/baseline)

Pass file paths directly, as in `composer analyse src/Example.php` or `composer refactor:apply src/Example.php`. `analyse` passes those paths to both checks. Options passed to `analyse` apply to Pint. Use `--` before Composer script options, as in `composer analyse -- --verbose`.

Both modes of `analyse` use the project's `pint.json` when present. Otherwise, Canary loads the built-in rules from `.php-cs-fixer.php` or `.php-cs-fixer.dist.php`. For a run with no paths or Pint options, it uses that config's file finder as well. Project-registered PHP CS Fixer rules are available through the PHP CS Fixer CLI.

Both checks run when Pint reports formatting violations, and `analyse` fails if either check fails. To run static analysis by itself or pass PHPStan options, use `vendor/bin/phpstan analyse`. Add `--configuration=phpstan.ci.neon` for GitHub Actions output.

Apply mode uses PHPStan's built-in `--fix`. Rules must provide an automated fix, and PHPStan can also remove unused ignores from source files, configuration and baselines. Static analysis runs in check mode with Pint's `--test`, `--dirty`, or `--diff` options. Pass explicit paths to scope both tools' fixes to specific files. [PHPStan auto-fixes](https://phpstan.org/user-guide/fixing-errors-automatically)

Canary uses the production autoload paths in a package's `composer.json` to find its source files. Laravel apps with an `app` directory use that directory for PHPStan and Rector. The generated PHP CS Fixer config also includes development autoload paths and existing `config`, `routes`, and `tests` directories. Edit the tool configurations to change the paths or rules for your project.

## Development

To set up a development environment for Canary, clone the repository and install the dependencies:

```sh
git clone https://github.com/stickeeuk/canary.git
cd canary
composer install
```

You can then run the tests and use the tools locally as needed.

```sh
composer test
```

To test in a project add the following to your `composer.json` under `repositories`:

```json
{
    "type": "path",
    "url": "../canary",
    "options": {
        "versions": {
            "stickee/canary": "5.0.x-dev"
        },
        "symlink": true
    }
}
```

Then run

```sh
composer require --dev 'stickee/canary:^5' --with-all-dependencies
composer exec -- canary init --force
```

## Contributions

Contributions are welcome!

Improvements to any of the amalgamated open source tools should be directed towards their respective repositories.

## License

Canary is open source software licensed under the [MIT license](https://opensource.org/licenses/MIT).
