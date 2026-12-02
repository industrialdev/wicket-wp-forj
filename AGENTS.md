# AGENTS.md: wicket-wp-forj

## Project Overview

WooCommerce plugin that records course purchases in Forj Learn (Mobilize API v1.1) through Action Scheduler, confirms fulfilment, and cancels on refund. Depends on WooCommerce only; no Wicket base plugin.

Docs: `docs/index.md`. Read `docs/engineering/overview.md` before changing code. Atlas package entry: `pylon://packages/wicket-wp-forj.md`.

## Development Commands

Run tooling in the wicket-dev `php` container, not on the host.

```bash
composer install              # dev tools (php-cs-fixer)
composer cs:lint              # check coding standards
composer cs:fix               # fix coding standards
composer production           # before committing: cs:fix, then no-dev optimized autoloader
```

Unit tests live in Wicket Warden (`qa/tests/Unit/Forj/`): `cd qa && composer test:unit:forj`.

`vendor/` is committed with the no-dev autoloader only (`vendor/autoload.php`, `vendor/composer/`), because SatisPress ships the repo as-is. Run `composer production` before committing so dev packages never land in git.

## Architecture

```
wicket-wp-forj.php           guards, autoloader, plugins_loaded -> Plugin::init()
src/Plugin.php               builds services, registers every hook
src/PluginContext.php        readonly paths/URL value object
src/Services/Settings.php    wicket_forj_settings option, encryption, namespaces
src/Services/ForjClient.php  HTTP + per-minute request budget
src/Services/PurchasePayload.php  purchase body for one line item
src/Services/PurchaseSync.php     order triggers, send/check/cancel jobs, line-item status
src/Services/Admin.php       WooCommerce > Forj Learn page, product checkbox, order UI
views/settings-page.php      settings page template
uninstall.php                deletes wicket_forj_settings
```

Conventions (atlas `conventions/plugin-initialization.md`): only `Plugin` calls `add_action`/`add_filter`; services are `final`; `declare(strict_types=1)` everywhere; hook callbacks accept `mixed` and validate.

## Coding Standards

- PHP 8.3+, PSR-12/PER-CS via php-cs-fixer.
- WooCommerce CRUD only for orders, items and products (HPOS-safe). The one direct query reads `woocommerce_order_itemmeta` for failed items, because WooCommerce has no CRUD query for item meta.
- Keep it lean: no new abstractions without a second use.

## Security

- Credentials use the write-only secret field: never print a stored value; a blank submit keeps it. Encrypted with sodium, key from `wp_salt('auth')`.
- Admin actions check `manage_woocommerce` and a nonce.
- Base URLs must be HTTPS (Basic auth).

## Filters Reference

- `wicket_forj_namespaces`: override external-ID namespaces.
- `wicket_forj_purchase_payload`: change the purchase body.

## Release Process (Automated)

`.github/workflows/release.yml` bumps the version, updates `CHANGELOG.md` and tags on merge to `main`. Never bump versions, edit the changelog or create tags by hand. Use `#minor`, `#major` or `#norelease` in the PR title. Use conventional commits.
