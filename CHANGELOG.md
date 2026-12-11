# Changelog

All notable changes to WP Texy! are documented in this file.

## [0.0.3] - 2026-12-11

### Fixed

- Password-protected posts are no longer rendered from `post_content`; the password form is preserved.
- `the_content` renders the filtered `$content`, so `<!--more-->` and `<!--nextpage-->` keep working.
- Cached HTML keeps backslashes (`wp_slash()` on save); cache format version bumped to 2.
- KSES is disabled only for Texy post types, with a nonce bound to the specific post.
- Cache rebuild warms the cache even when the policy snapshot is unchanged.
- Typography filters removed for a Texy post are applied manually to other content on the page.
- Archive and excerpt rendering falls back safely instead of throwing.
- Invalid UTF-8 is preserved as U+FFFD in fallback output.
- `Settings` normalizes boolean values from JSON import (`0`, `"false"`, `"off"`).
- Multisite uninstall cleans every site in the network.
- `Cache::bumpEpoch()` is monotonic even within the same second.

### Added

- Test bootstrap with `ABSPATH` and WordPress hook stubs; 93 tests / 185 assertions.
- `readme.txt`, `LICENSE`, `CHANGELOG.md` and directory `index.php` files.
- `render_config` context key for `wp_texy_render()`; the API uses plugin settings by default.

## [0.0.2] - 2026-12-07

### Added

- Initial public version: Texy! engine integration, security profiles, HTML/URL policies, policy snapshots, render cache, settings page and WP-CLI cache commands.
