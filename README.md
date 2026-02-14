# Drupal PHP 8.4/8.5 Compatibility Checker

CLI checker for Drupal 10/11 custom modules and contrib patches.

## What it checks

- `composer.json` PHP constraint coverage for both PHP `8.4` and `8.5`
- Drupal `.info.yml` `core_version_requirement` coverage for both Drupal `10` and `11`
- High-risk PHP patterns in module code and patch additions:
  - `create_function()`
  - `call_user_method*()`
  - `each()`
  - `utf8_encode()/utf8_decode()`
  - implicit nullable typed params (`Type $x = null`)

## Usage

```bash
composer install
./bin/drupal-php-compat-check /path/to/module
./bin/drupal-php-compat-check /path/to/module --patch /path/to/issue.patch --format json
```

Exit code is `1` when errors are found (`--fail-on warning` also fails on warnings).
