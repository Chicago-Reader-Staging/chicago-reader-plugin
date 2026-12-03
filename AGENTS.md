# AI Agent Instructions

Guidance for AI coding agents working in this repository. Code here follows the conventions of the Newspack monorepo, [newspack-workspace](https://github.com/Automattic/newspack-workspace): its root `AGENTS.md` and `plugins/newspack-plugin/AGENTS.md`. Where this repository differs, this file says so. Tool-specific files (`CLAUDE.md`, `.github/copilot-instructions.md`) reference this file.

## Overview

The Chicago Reader custom plugin for the Newspack platform, built from the Newspack starter template for custom plugins. It runs on the live chicagoreader.com site.

| Branch | Deploys to |
| --- | --- |
| `alpha` | Staging, on push (`deploy-to-staging.yml`) |
| `release` | Production, on push (`deploy-to-prod.yml`) |
| `trunk` | Nothing; the base for feature branches |

## Workspace layout

| Path | Contents |
| --- | --- |
| `plugin.php` | Main plugin file with header and bootstrap |
| `inc/Module_Loader.php` | Discovers modules and loads the active ones on `plugins_loaded` |
| `inc/Modules/<ModuleName>/` | One self-contained feature per directory: `module.php`, `info.json`, class files |
| `src/` | JavaScript and SCSS source, built with `@wordpress/scripts` |
| `tests/unit-tests/` | PHPUnit tests |

Modules are switched on at Settings > Custom Modules, stored in the `ChicagoReader-modules` option.

## Conventions

**File structure** — one class per file under `inc/`, autoloaded by Composer PSR-4 (`ChicagoReader\` → `inc/`), so the file name is the class name: `inc/Modules/MemberAccess/Status_Map.php` holds `ChicagoReader\Modules\MemberAccess\Status_Map`. This is the one place this repo departs from Newspack, whose files are `class-<name>.php` with a classmap. Run `composer dump-autoload` after adding a class.

**Class pattern** — the static `init()` pattern Newspack uses for new classes:

```php
namespace ChicagoReader\Modules\My_Module;

defined( 'ABSPATH' ) || exit;

/**
 * What the class is for, and why it works the way it does.
 */
final class My_Feature {
	/**
	 * What the constant holds.
	 */
	const OPTION_NAME = 'chicago_reader_my_module_settings';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_things' ] );
	}
}
```

`module.php` calls each class's `init()`. Nothing runs at file load except that call: every side effect happens in a hook callback. Classes that should not be extended are `final`.

**Naming** — options, hooks, transients, Action Scheduler hooks and custom tables `chicago_reader_<module>_<name>`; post and user meta `_chicago_reader_<name>`; REST namespace `chicago-reader/v1`; WP-CLI commands under `wp chicago-reader <module>`; text domain `chicago-reader`. Methods use Newspack's verbs: `get_*`, `is_*`, `has_*`, `maybe_*`, `filter_*` for filter callbacks, `api_*` for REST callbacks, `cli_*` for WP-CLI callbacks.

**Comments** — every file has a file docblock with `@package ChicagoReader`. Every class docblock explains what the class is for and why it works the way it does, in full paragraphs. Every constant and property has its own docblock. Method docblocks have a one-line summary, a blank line before `@param`, a blank line before `@return`, and a blank line before `@throws`. Inline comments explain why, never what. Full sentences, ending with a period.

**Code** — short array syntax `[ ]`. Return types on every new method except `init()`, which stays untyped as in Newspack's own example; a method whose return has no single PHP 7 type (`true` or a `WP_Error`, or `mixed` such as a settings getter) documents it with `@return` instead, since PHP 7 has neither union types nor `mixed`. Yoda conditions are not required. Every user-facing string is wrapped for translation with the `chicago-reader` text domain. Escape at output (`esc_html()`, `esc_attr()`, `esc_url()`).

**Standards** — PHP: WordPress-Extra, WordPress-Docs, WordPress-VIP-Go, via `phpcs.xml`. JS and SCSS: ESLint and Stylelint via `@wordpress/scripts`.

**Database** — custom tables follow Newspack's `Push_Log` pattern: a schema version option, `dbDelta()` with two spaces after `PRIMARY KEY`, the version recorded only once the table exists, and an hourly retry after a failed creation. Every raw query goes through `$wpdb->prepare()` and carries `// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching`.

**Logging** — `Newspack\Logger::log( $payload, self::LOGGER_HEADER )`, which writes only when `NEWSPACK_LOG_LEVEL` is defined. Never log a secret, a token or a request body.

**Newspack APIs** — read the class you intend to call in newspack-workspace, at the version installed on the site, rather than trusting a remembered signature. "Reader Activation" in code is "Audience Management" in the product: use the product name in anything a publisher or reader sees.

**Commits** — Conventional commits (`<type>(<scope>): <subject>`). The `commit-msg` hook runs commitlint with `@commitlint/config-conventional`, as newspack-workspace does, plus a 72-character subject limit. Subject on one line, no body (commitlint cannot tell a body from the trailers, so this one is by convention); `Co-Authored-By` trailers after a blank line. Types: `feat` and `fix` for publisher-visible change, otherwise `chore`, `ci`, `docs`, `test`, `refactor`, `perf`, `build`, `style`, `revert`. Reference the Linear issue (`NOI-123`) in PR descriptions.

## Security

From newspack-workspace `.claude/claude-security-guidance.md`:

- A nonce is not an authorization check. Every admin, AJAX and form handler checks a capability too.
- REST routes use a real `permission_callback`. `__return_true` is not used: a machine endpoint verifies its signature or shared secret in the permission callback, as Newspack's Salesforce webhook does, and fails closed when no secret is saved.
- Credentials stored in `wp_options` never appear in a REST response, log line, error message, form value or JS payload.
- Any path emitting personalized or gated output calls both `batcache_cancel()` and `nocache_headers()`.

## Lint and test

```bash
composer run lint                               # PHPCS, whole plugin
./vendor/bin/phpcs --standard=phpcs.xml -n <path>  # PHPCS, one path
./vendor/bin/phpcbf --standard=phpcs.xml <path>    # Auto-fix, one path
composer run test                               # PHPUnit, tests/unit-tests
npm run lint:js
npm run lint:css
```

The husky `pre-commit` hook runs lint-staged and blocks the commit on any lint failure. The `commit-msg` hook runs commitlint. CI lints and runs the unit tests on every pull request.

## Pull requests

- Feature branches from `trunk`, named with the Linear issue: `feature/NOI-123-short-name`.
- **Squash merge** (`gh pr merge --squash`). Promotions between `trunk`, `alpha` and `release` use merge commits.
- **Never push, merge, mark a PR ready, or tag a reviewer unless asked.** Merging into `alpha` deploys to staging; merging into `release` deploys to production.
- **Self-review before handoff.** A PR stays in draft until a self-review clears its blocking issues.
- **PR bodies follow newspack-workspace's template**: an opening paragraph on why, `## What changes` with a "With this change:" list and the Linear reference, `## How to test` as numbered steps, and a collapsed **Technical details** section.
