# Development

```bash
composer install
composer test       # PHPUnit
composer phpstan    # PHPStan, max level
composer cs-check   # php-cs-fixer, dry-run
composer cs-fix     # php-cs-fixer, apply fixes
composer ci         # validate --strict + test + phpstan + cs-check, as in CI
```

## Where to make repository changes

| Concern | Source of truth |
| --- | --- |
| Card data and its format | [`src/Domain/`](../src/Domain/) and [card format](card-format.md) |
| Board policy and configuration | [`src/Config/`](../src/Config/) and [configuration](configuration.md) |
| Safe mutations and conflicts | [`src/Mutation/`](../src/Mutation/) and [concurrency](concurrency.md) |
| Queries, validation and verification | [`src/Query/`](../src/Query/), [`src/Verification/`](../src/Verification/) and [`src/Board.php`](../src/Board.php) |
| CLI / typed consumers | [`src/Cli/`](../src/Cli/), [CLI guide](cli.md) and [PHP API](php-api.md) |

See [`CONTRIBUTING.md`](../CONTRIBUTING.md) before opening a pull request.
