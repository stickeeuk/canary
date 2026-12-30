# Upgrade guide

## Upgrading from Canary 4

From the root of your project, update your development dependency to Canary 5 and allow Composer to update related dependencies.

```sh
composer require --dev 'stickee/canary:^5' --with-all-dependencies
```

After Composer finishes, run Canary setup again.

```sh
composer exec -- canary init --force
```

For Laravel projects, this adds the Laravel analysis and refactoring dependencies directly to your development requirements. Every run of `canary init` replaces existing definitions for `analyse`, `analyze`, and `refactor` with Canary's defaults and removes any scripts named `fix`, `suggest`, or `improve`. Rename any custom scripts under those names that you want to keep before running setup. Regular init preserves existing tool configs. Canary still provides the `Stickee\PhpCsFixerConfig` classes, so existing PHP CS Fixer configs using that namespace continue to work.

Canary formats with Pint using `pint.dist.json`. Move any PHP CS Fixer rules or finder settings you want to share into that file. If your project already tracks `pint.json`, `phpstan.neon`, or `rector.php`, move shared settings into the corresponding `.dist` config and update CI commands and config includes that point at the old filenames. Run direct Pint commands in CI with `--config=pint.dist.json`. Setup adds local override filenames to `.gitignore`. Git continues tracking any override already in the index until you move it or remove it from the index. Registered PHP CS Fixer classes are still available to projects that call PHP CS Fixer directly.

`composer analyse` checks formatting with Pint and runs PHPStan or Larastan. Use `composer analyse:apply` in place of `composer fix` to apply available static-analysis fixes and format the code. Use `composer refactor` in place of `composer suggest` to preview Rector changes. Use `composer refactor:apply` in place of `composer improve` to apply them and format the files Rector changed. Canary requires PHPStan 2.3.5 or later and Rector 2.8.5 or later. If a workflow passes PHPStan options, use `vendor/bin/phpstan analyse` with those options.

If your project directly requires any of `stickee/larastan-config`, `stickee/php-cs-fixer-config`, or `stickee/rector-config`, remove those requirements after migrating any references to their installed files. The relation return-type migration config is now at `vendor/stickee/canary/dist/add-generic-return-type-to-relations.php`.

Review and commit the resulting changes to your project.

## Upgrading to `4.0` from `3.x`

This is a major release with lots of breaking changes coming from the tools Canary relies on, mainly PHPStan going from `v1` to `v2`.

Please first read [Larastan's upgrade guide](https://github.com/larastan/larastan/blob/3.x/UPGRADE.md) and then come back here before you do anything.

### Code related to Carbon has been removed
######  Likelihood Of Impact: None

This part of the Larastan guide has been done for you.

### Other dependencies that rely on PHPStan
######  Likelihood Of Impact: Low

You _may_ need to update other dependencies that rely on PHPStan, such as `spatie/laravel-ray`.

```sh
composer update namespace/name --with-all-dependencies
```

### Canary installation directory has changed
######  Likelihood Of Impact: High but not technically necessary

PHP CS Fixer changed their recommendation on where to install tools and we have followed that recommendation with Canary.

Instead of installing into the `tools/canary` directory, Canary should now be installed into the same directory as your app.

```sh
rm -rf tools/canary
composer require --dev stickee/canary:^4
```

### Correct return types for model relation methods
######  Likelihood Of Impact: High

Larastan has made a change which means that models should now return generic types for their relations.

**After** updating to Canary v4 you can run Rector to add these for you.

```sh
vendor/bin/rector process app -c vendor/stickee/rector-config/dist/add-generic-return-type-to-relations.php
```

If you have any issues with this you can try:

```sh
# removing the memory limit
vendor/bin/rector process app -c vendor/stickee/rector-config/dist/add-generic-return-type-to-relations.php --memory-limit=-1
```
and/or

```sh
# limit Rector to only the models directory
vendor/bin/rector process app/Models -c vendor/stickee/rector-config/dist/add-generic-return-type-to-relations.php
```

or alternatively follow the [Larastan guide](https://github.com/larastan/larastan/blob/3.x/UPGRADE.md#correct-return-types-for-model-relation-methods) directly.

### Configuration files
######  Likelihood Of Impact: High

Some of the configuration files have been updated.

You should follow the Installation Instructions from the README to copy the config files into your repo and commit them.

### GitHub Actions Workflow
######  Likelihood Of Impact: High

You will need to change the commands that GitHub Actions runs in a `.github/workflows/php.yaml` or equivalent file.

```diff
- tools/canary/vendor/bin/canary analyse
+ vendor/bin/phpstan analyse
```

```diff
- tools/canary/vendor/bin/canary fix
+ vendor/bin/php-cs-fixer fix
```
