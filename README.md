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

Every run of `canary init` sets `analyse`, `analyze`, `analyse:apply`, `analyze:apply`, `refactor`, and `refactor:apply` in `composer.json`, replacing any existing definitions for those scripts. It removes any scripts named `fix`, `suggest`, or `improve`. Setup creates `phpstan.dist.neon`, `phpstan.ci.neon`, `pint.dist.json`, and `rector.dist.php` as needed. Commit the generated configs, Composer changes, and `.gitignore`.

For local experiments, copy a shared config to `phpstan.neon`, `pint.json`, or `rector.php`. Canary uses the local config when present and falls back to the shared config otherwise. Setup adds the local filenames to `.gitignore`. The generated PHPStan CI config includes the shared PHPStan config.

Run `composer exec -- canary init --force` to regenerate the shared tool configs.

Run `composer exec -- canary init --clean` for a reset. It writes fresh `pint.dist.json`, `phpstan.dist.neon`, `phpstan.ci.neon`, and `rector.dist.php`, then removes local overrides and recognised legacy config files. It also removes workflows named `canary`, `php`, `phpstan`, `php-cs-fixer`, or `rector` with either a `.yml` or `.yaml` extension.

## Usage

| Command | What it does |
| --- | --- |
| `composer analyse` or `composer analyze` | Check PHPDoc and Pint formatting and run PHPStan or Larastan. |
| `composer analyse:apply` or `composer analyze:apply` | Apply available static-analysis fixes, PHPDoc fixes, and Pint formatting. |
| `composer analyse -- --ignore-all` | Refresh the PHPStan or Larastan baseline and check PHPDoc without editing source files. |
| `composer refactor` | Show Rector's proposed changes without editing source files. |
| `composer refactor:apply` | Apply Rector's changes and run the formatters on the files Rector changed. |
| `composer refactor -- --ignore-all` | Add reported rules to the config's global skip list and repeat the dry run until it passes, up to five passes. |

Use `composer refactor -- --ignore-all` when adding Canary's refactor check to CI for an existing project. Commit the updated Rector config so you can enable the check immediately while deferring existing findings. Then remove one rule from the skip list at a time, fix its findings, and commit the changes to turn that rule back on in CI.

Use `composer analyse -- --ignore-all` to generate or refresh `phpstan-baseline.neon` for all paths in the project's PHPStan config. Canary includes the baseline in that config and reruns static analysis. It repeats up to five times while the baseline keeps changing. Findings that PHPStan cannot put in a baseline still fail the check. Commit the baseline and config to defer current findings while continuing to check for new ones. [PHPStan baselines](https://phpstan.org/user-guide/baseline)

Pass file paths directly, as in `composer analyse src/Example.php` or `composer refactor:apply src/Example.php`. `analyse` passes those paths to the formatters and static analysis. Use `--dirty` or `--diff` without explicit paths to select files for formatting from Git. Use `--` before Composer script options, as in `composer analyse -- --verbose`.

Canary uses Pint for PHP libraries and Laravel projects. Its default config uses Pint's Laravel preset with Stickee overrides, including the `!$value` negation style. Pass `--config` to select an explicit Pint config. Before setup, Canary uses its bundled rules with Pint's default file discovery. A separate PHP CS Fixer pass enforces fully qualified PHPDoc types because Pint cannot load that custom rule. Canary disables PHPDoc shortening for its Pint runs so both tools agree.

Canary reports formatting and static-analysis violations in the same run. To run static analysis by itself or pass PHPStan options, use `vendor/bin/phpstan analyse`. Add `--configuration=phpstan.ci.neon` for GitHub Actions output.

Apply mode uses PHPStan's built-in `--fix`. Rules must provide an automated fix, and PHPStan can also remove unused ignores from source files, configuration and baselines. Static analysis runs in check mode with Pint's `--test`, `--bail`, `--dirty`, or `--diff` options. Pass explicit paths to scope formatting and static-analysis fixes to specific files. [PHPStan auto-fixes](https://phpstan.org/user-guide/fixing-errors-automatically)

Canary uses the production autoload paths in a package's `composer.json` to find its source files. Laravel apps with an `app` directory use that directory for PHPStan and Rector. The generated `pint.dist.json` also covers development autoload paths and existing `config`, `routes`, and `tests` directories. Display options such as `--verbose` use the same configured files. Edit the tool configurations to change the paths or rules for your project.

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
composer require --dev 'stickee/canary:^5@dev' --with-all-dependencies --no-interaction
composer exec -- canary init --force
```

## Contributions

Contributions are welcome!

Improvements to any of the amalgamated open source tools should be directed towards their respective repositories.

## License

Canary is open source software licensed under the [MIT license](https://opensource.org/licenses/MIT).
