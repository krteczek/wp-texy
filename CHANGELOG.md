# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.3] - 2027-01-01

### Added

- Brand assets in `assets/` (icon and banner, SVG and PNG) included in the plugin ZIP; the same files live in `.wordpress-org/` for the WordPress.org directory.

## [0.2.2] - 2026-12-28

### Fixed

- The admin comment reply box on the post screen no longer shows HTML QuickTags when Texy comments are enabled; the reply is Texy source like any other comment.

## [0.2.1] - 2026-12-27

### Fixed

- The `guest` profile now includes `SpanQuotes`, so named Texy links (`"text":https://…`) parse in guest comments instead of staying literal with only the bare URL autolinked. Found with a live guest comment on wp.krteczek.cz. `Profiles::VERSION` bumped from 5 to 6.

## [0.2.0] - 2026-12-25

### Added

- `wp_texy_config()` also returns `comments` and `terms` (whether the owner consciously enabled Texy comments / term descriptions, under the same names as in the settings), `excerpt_words`, and `guest_source_limit` (the 16 KiB byte ceiling for guest content, straight from the render constant `Plugin::MAX_GUEST_SOURCE_LENGTH`), so an editor integration can offer a comment editor with a matching byte counter without reaching into the plugin settings. Additive within API version 1; consumers detect the keys by presence. On a configuration error the fail-closed payload reports `comments: false` and `terms: false`.
- `wp_texy_effective_policy(int $post_id, int $saver_id)` public API: the intersection of the post policy (author and stored snapshot) and the saver's policy, built through the same path as the snapshot stored on save, so a `wp_texy_policy` filter narrowing by `saver_id` applies in an editor preview exactly as on save. Invalid IDs, a missing post and filter errors fail closed to the strictest policy. Additive within API version 1; consumers detect it with `function_exists()`.
- Integration CI job: installs WordPress, activates the plugin and runs `phpunit-integration.xml`.
- Reproducible installable ZIP build (`tools/build-zip.php`) and a tag-triggered GitHub Release workflow with a clean-WordPress installation check.
- `wp_texy_source( $post_id )` public API returning a post's Texy source for server-side integrations (null for missing or non-Texy posts, never the fallback HTML), additive within API version 1.
- Deterministic ZIP packaging with preflight validation, atomic replacement and a package-structure check (`tools/check-package.php`).
- Bundled Texy 4.0.1 license and third-party attribution are verified in the packaged ZIP.
- English source strings for all user-facing text (settings page, meta box, WP-CLI output, startup notices) with a bundled Czech translation (`languages/wp-texy.pot`, `wp-texy-cs_CZ.po`; the binary `.mo` is not tracked in the repository, the ZIP build compiles it from the `.po` with `tools/compile-mo.php`); the emergency startup notice loads the bundled translation too, so a ZIP install outside WordPress.org is localized as well. Code comments in the distributed code and build tools are English too.

### Changed

- The Texy source now lives in `post_content_filtered` and `post_content` holds safe fallback HTML (rendered under the post policy, passed through `wp_kses_post()`, with `<!--more-->`/`<!--nextpage-->` markers reinserted). Deactivation is no longer a security risk, search/RSS/foreign plugins see finished HTML, and the foreign `the_content` guard with its source-hash index and the deactivation warning/guard template are gone. Legacy posts (source still in `post_content`) keep rendering and convert on their next save or via the new idempotent `wp texy migrate-filtered [--apply]` command (dry-run by default). An unverified edit of `post_content` (REST, WP-CLI, another plugin) is overwritten by HTML regenerated from the stored source; editors write the source through the form or the new REST field `texy_source` (reading it requires `edit_post`; `content.raw` stays safe HTML). Revisions and autosaves carry the source through `_wp_post_revision_fields`.
- Policy intersection now intersects URL schemes as well: an author saving or previewing a trusted post no longer keeps the trusted-only `ftp` scheme. A `wp_texy_policy` filter may genuinely narrow the scheme list; a scheme pattern that cannot be parsed into a scheme list fails closed to no schemes in an intersection and cannot narrow a policy through the filter.
- Default settings now run Texy for the site owner's own content after activation: post types `post` and `page` (was `post` only) and term descriptions on (was off); typography and hyphenation stay on. Comments remain opt-in and off by default, because they are visitor content. Every feature stays separately switchable on the settings page, and the Plugins screen now links to it (`plugin_action_links`).
- The `guest` profile includes code blocks (`FencedCode`, `Delimited`, `DelimitedCode`, `DelimitedPre`), so visitors can post escaped code examples in comments once the owner enables Texy comments; raw HTML stays forbidden for guests and `/--html` does not pass. `Profiles::VERSION` bumped from 3 to 4.
- The `guest` profile now allows every Texy list type (`List`, `ListDecimal`, `ListRoman`, `ListAlpha`, `DefinitionList`); headings, tables and images stay forbidden for guests. `Profiles::VERSION` bumped from 4 to 5.

- The processed Texy source limit is lowered from 1 MiB to 160 KiB, matching Texyla's request ceiling; a longer source is not rendered and output fails closed to the escaped source (saving and editing are unaffected).
- CI runs unit tests and PHPStan on PHP 8.4, 8.5 and 8.6 and integration tests against pinned WordPress 7.0 and 7.2; the release workflow now depends on the full CI checks (unit tests, PHPStan, integration tests, package verification) before publishing.
- The `author` profile no longer includes the `HtmlComment` syntax, so raw HTML comments cannot smuggle markup past the profile.
- Render cache format bumped to 4 (several fingerprint slots in one post meta record; format 3 was the single-record fingerprint + HTML layout).
- Supported WordPress series is explicitly 7.x: the minimum is 7.0, the plugin is tested up to 7.2, beta and RC builds of the 7.x series are accepted, and other major versions are rejected at startup.
- `wp_texy_config()` returns the effective post types including the `wp_texy_post_types` filter.
- Cache fingerprint includes `wp_texy_syntaxes_fingerprint` so custom syntax changes invalidate cached HTML.
- Integration CI fails hard when WordPress or the active plugin is unavailable; local runs still skip.

### Fixed

- A PHP code block in a Texy comment or term description survives saving whole. The save-time KSES chain read `<?php … <script>` as one bogus tag and ate the beginning of the block up to the next `>` (in a live comment, everything before the `>` of a `<script>` mentioned in a PHP comment), disallowed tags in code samples (`<div>`) lost their tags, and arrows KSES stored as `-&gt;` rendered double-escaped (`-&amp;gt;`). Every tag-like `<` is now stored encoded as `&lt;` before KSES runs — still safe as plain text with the plugin deactivated — and the guest render decodes the `&lt;`/`&gt;`/`&amp;` entities KSES produces back to the source, so `<?php`, `->`, `?>` and `<script>` show in code exactly as written, escaped by the guest profile. A deliberately written `&lt;` entity decodes the same way (indistinguishable from the KSES encoding in the stored form); `&amp;lt;` keeps the literal entity in code.
- Text between forbidden atomic HTML tags (`textarea`, `script`, `style`, `iframe`, `title`, `xmp`, `noembed`, `noframes`) in a Texy comment or term description no longer disappears on save. WordPress 7.2 `wp_kses()` treats these elements as one atomic token and removes a disallowed element together with its content, so a comment mentioning `<textarea>` lost the whole source up to a much later `</textarea>` before the guest render ever saw it (the guest render itself escapes the tags and keeps the content). The opening `<` of atomic tags is now stored encoded as `&lt;` — safe as plain text even with the plugin deactivated or Texy comments switched off — and decoded back for the guest render, where the tag is escaped like any other raw HTML and code samples show the tag, not the entity. Other disallowed tags (`form`, `div`, …) lose only their tags in KSES and keep their content, as before.
- A pending comment preview keeps its Texy formatting. Core strips every tag from an unapproved comment when the commenter did not consent to the comment cookies (`show_pending_links` off) — Walker_Comment in classic themes, the `core/comment-content` block in block themes — to remove links, which left the guest looking at the raw Texy source glued into one paragraph. The preview now restores the guest-profile HTML with links unwrapped to plain text, so formatting shows exactly as after approval while an unapproved comment still gains no clickable spam link. The restore also holds when `wpautop` runs over the stripped text and leaves paragraphs behind, and a second pass through the `comment_text` chain over already-stripped text cannot overwrite the stored full HTML with a degraded paragraph-only render.
- The comment edit screen no longer shows WordPress HTML QuickTags above the Texy source when Texy comments are enabled; core renders that form through `wp_editor()` with HTML buttons, which would insert markup into the source. With Texy comments off the screen is untouched.
- REST typography filters are disconnected and restored around every dispatch that reaches a handler (`rest_request_before_callbacks`/`rest_request_after_callbacks` with a request stack), so `rest_do_request()`, batch sub-requests, embeds and handler errors no longer leave `wpautop`/`wptexturize` disconnected in a long-lived process, and a nested dispatch cannot restore them for the outer Texy request.
- `wp texy migrate-filtered` reports posts whose conversion failed and continues with the rest of the batch; failed posts stay legacy and a re-run retries them.
- The KSES bypass restore keeps the source slashed, as core expects in `wp_insert_post_data`: unslashing it in the filter made core's own unslash strip real backslashes, so a Texy code block's closing `\--` was stored as `--`.
- Revisions and autosaves of a verified Texy post keep the source whole again: core saves them through `wp_insert_post()` as a `revision` post with the verified post in `post_parent`, and the scoped KSES bypass now restores the source for that case too (a revision of any other parent still goes through KSES). Restoring a revision or previewing an autosave no longer loses HTML code samples for authors without `unfiltered_html`. Other `content_save_pre` filters run twice for the verified post as a consequence of the restore design; this is now documented.
- A snapshot disabling a custom syntax whose extension is no longer active no longer breaks rendering: unknown disabled syntaxes are skipped in `Policy::applyTo()` instead of throwing on every view (unknown enabled syntaxes still fail closed).
- Policy intersection of two wildcard policies no longer disables a built-in syntax explicitly enabled on one side; custom syntaxes still require explicit grants from both.
- `Policy::fromArray()` validates `allowedTags` attribute lists (bool or list of strings) and class/style lists; a malformed snapshot now reads as the strictest policy instead of passing through.
- Preview renders no longer write the render cache of the original post, so previewing unsaved content cannot evict published slots.
- The content fingerprint hashes content and excerpt separately, so a shifted content/excerpt boundary containing the old separator cannot keep the same hash. A stored hash in the old format is still accepted as a match for unchanged content and rewritten in the new format on the next save, so the upgrade does not narrow snapshots.
- Multisite uninstall cleans derived data on every site (by uninstall time the plugin is deactivated everywhere, so a network-activation check could never pass), and uninstall keeps the `_wp_texy` flag, the policy snapshot and the stored source, so a reinstall finds them intact.
- Startup checks the PHP `mbstring` extension Texy requires (`Requirements::PROBLEM_MBSTRING`, declared in `composer.json` too); the release ZIP bundles `vendor/`, so Composer never checks it on the target server and the plugin previously booted only to render fallbacks.
- The terms setting is labelled "term descriptions (all taxonomies)", which is what `term_description` always processed; the label and documentation no longer claim only categories and tags.
- The cache record cap (1 MiB) now applies to the serialized JSON record (`JSON_UNESCAPED_UNICODE` plus a post-serialization size check dropping the oldest slots), not just to the raw HTML lengths before encoding.
- The settings page warns that removing a post type does not unflag existing Texy posts: they keep rendering as Texy, but the block editor and KSES apply again on edit and can damage the source.
- Archive excerpts are cached in their own fingerprint slot and render only the first 8 KiB of the source; guest comments and term descriptions longer than 16 KiB are no longer rendered on every request but printed escaped as text. A single pathological post or comment can no longer cost seconds of CPU per anonymous page view.
- The error fallback strips hidden `/--comment` blocks (including nested and unclosed ones), so an author's non-public notes no longer leak when rendering fails, for example for a source over the length limit.
- The emergency sanitizer now also covers `comment_text` and `term_description` when Texy comments/terms are enabled, escaping their HTML the way the guest profile would instead of printing raw HTML from a user with `unfiltered_html`.
- The KSES translator no longer passes dangerous tags or attributes added by a `wp_kses_allowed_html` filter (`script`, `iframe`, `object`, `meta`, `link`, `srcdoc`, `poster`, `data`, `formaction`, `ping`, …) to Texy, which does not check their values by protocol the way KSES does.
- A present but invalid `post_id` in the public API (string, zero, negative) now yields the guest policy instead of silently falling back to the supplied `author_id`.
- Exceptions outside the Texy render itself (throwing third-party filters, corrupt data, database errors in policy/config/fingerprint/cache I/O) no longer turn content, excerpt, RSS, comment or term output into a 500 or raw HTML; output fails closed to the escaped source, archives and excerpts to a truncated escaped excerpt. `wp_texy_policy()` returns the strictest policy and `wp_texy_config()` a safe generic configuration on error, and a corrupt policy snapshot reads as the strictest policy instead of falling back to the author's.
- Saving a post can no longer fail because of policy or cache handling; if a narrower snapshot cannot be stored, the strictest policy is stored instead so an older wider snapshot does not stay in force.
- The render cache holds several fingerprint slots per post (whole content, `<!--nextpage-->` pages, `<!--more-->` detail, REST shape) instead of one, so alternating views no longer overwrite each other's cached HTML. Error fallbacks are never cached as successful HTML, oversized records are not cached, and cache rebuild counts only posts that actually end up with valid cached HTML.
- `post_id` now always wins over `author_id`; a supplied author can no longer override the post author.
- Empty tag/class/style arrays in a narrowed policy are treated as restrictive `false` instead of being rejected.
- Architecture documentation no longer calls the implemented `wp_texy_grants` filter planned.
- Custom syntaxes without a fingerprint bypass the cache and purge stale cached HTML.
- The `trusted` wildcard no longer enables custom syntaxes that are not explicitly granted; built-in syntaxes are unaffected.
- A policy that narrows `p => true` to `p => ['class']` is accepted as a subset instead of being rejected.
- The `wp_texy_policy` filter can no longer add a custom syntax through the trusted wildcard; custom syntaxes must be explicitly present in the base policy.
- Direct `Policy::applyTo()` now keeps custom syntaxes disabled under a wildcard unless they are explicitly granted.
- A custom syntax that is explicitly disabled in the base policy no longer makes a wildcard-only candidate look broader than it is.
- `the_excerpt`, `comment_text` and `term_description` no longer receive WordPress typography after Texy has already formatted their output.
- Excerpt typography wrappers keep their original position among core priority-10 filters, preserving `shortcode_unautop` behavior.
- Removed `wptexturize` is applied to non-Texy content at priority 9 and removed `wpautop` at priority 10, preserving the `wptexturize` → `wpautop` order.
- Restoring typography filters now keeps `wptexturize` before `wpautop`.
- Typography filter restoration now re-adds only filters WP Texy! actually removed.
- Manually applied typography on other content now uses only the `wptexturize`/`wpautop` callbacks that WP Texy! actually removed, in the original order.
- Content provenance checks now mirror WordPress pagination filters, block `nextpage` markers, force-balanced archive teasers, custom more links and the excerpt pipeline, so legitimate Texy content keeps rendering.

### Security

- KSES is never disabled: core filters both content fields and only the Texy source in `post_content_filtered` — a field core never prints — is restored for Texy posts (including revisions and autosaves). Everything else saved in the same request keeps core KSES filtering.
- A programmatic save without a current user (cron, import) now narrows the policy snapshot as a guest saver, exactly as `wp_texy_effective_policy($post_id, 0)` reports; previously the saver policy was skipped for `saver_id = 0`, so a new trusted post got a trusted snapshot and a content change kept it.
- Every `srcset` candidate is checked against the image URL policy in the render pass; Texy hands the whole value to the URL policy, which only sees the scheme at the start, so a forbidden scheme (`data:`, `javascript:`) as a later candidate passed. One forbidden candidate removes the whole attribute. Cache format bumped to 7.
- Policy resolution for a post derives the author from the post only; a forged `author_id` is ignored.
- Content that cannot be derived from the stored Texy source is now passed through `wp_kses_post()` instead of being emitted as raw stored HTML, closing the stored XSS path left by the intentional save-time KSES bypass.
- WP Texy! no longer disables KSES for `excerpt_save_pre`, and `get_the_excerpt()` sanitizes explicit Texy excerpts before they reach WordPress embed, REST or templates, closing the stored XSS through the core embed output.
- Production ZIP build and package verification reject `debug.php` and `*.log` artifacts.
- The policy snapshot is now narrowed by the user saving changed content as well as by the post author, so an editor without `unfiltered_html` can no longer store a script in a trusted post and have it rendered with the author's rights.
- A narrower policy snapshot is preserved across cache rebuilds and saves that do not change the content; promoting the author no longer revives previously escaped content until the author changes and saves the content.
- When the plugin cannot boot (unsupported WordPress/PHP version or missing `vendor/`), an emergency sanitizer still passes stored Texy content and excerpts through `wp_kses_post()` instead of printing the raw source. Deactivation remains a documented security risk.
- The KSES-to-Texy translator no longer copies `'tag' => true` verbatim: in WordPress it means "no attributes", in Texy "all attributes", so event attributes such as `onclick` could pass in the `comment` context. Global `'*' => true` is dropped.
- Untrusted authors can no longer write arbitrary `class`, `id`, `style` or `on*` attributes in raw HTML; they are removed during KSES translation, matching `allowedClasses`/`allowedStyles = false`.
- A render pass (`HtmlAttributePolicyPass`) now enforces `allowedClasses`/`allowedStyles` and the URL policy on raw HTML attributes for every profile, including trusted: URL attributes the Texy URL policy does not know (`poster`, `longdesc`, `data`, `formaction`, …) are checked by link/image category, so `poster="javascript:…"` no longer passes even for a trusted author, and a policy arriving through a filter or custom syntax cannot reopen closed attributes. The pass also removes `on*` attributes and `srcdoc` for every non-trusted policy (trusted is recognised by profile id and disabled nofollow, not by a wide `allowedTags`), and `ping` for everyone including trusted. Cache format bumped to 6.

## [0.1.0] - 2026-12-12

### Added

- Render comments as Texy when the new `comments` setting is enabled (`comment_text`, guest profile).
- Render category and tag descriptions as Texy when the new `terms` setting is enabled (`term_description`, guest profile).
- Apply Texy to `the_excerpt_rss`, so RSS excerpts no longer leak Texy syntax.
- New settings `comments` and `terms` (both off by default) on the WP Texy! settings page.
- `wp_texy_config()` for generic editor configuration (allowed syntax, locale, render settings, post types).
- `post_id` context for `wp_texy_policy()`, `wp_texy_render()` and `wp_texy_config()`; the stored policy snapshot is used when available.
- `wp_texy_policy` filter (narrowing only) and `wp_texy_grants` filter for the profile syntax map.
- `wp_texy_syntaxes` registry for custom server-side Texy syntax; registrars run before the policy is applied.
- Integration test suite against a real WordPress installation (`phpunit-integration.xml`, `tests/Integration`).
- GitHub Actions CI running PHPUnit and PHPStan on PHP 8.4.

### Changed

- Version bumped to 0.1.0.
- Minimum supported versions are WordPress 7.0 and PHP 8.4; the plugin checks both at startup.
- Feeds now remove `wpautop`/`wptexturize` for the whole feed request; non-Texy feed content gets the same typography manually.
- `docs/ARCHITECTURE.md` is now the single architecture document; `docs/ARCHITECTURE-AUDIT.md` was merged into it and removed.
- `CHANGELOG.md` follows Keep a Changelog 1.1.0 and uses an `Unreleased` section for upcoming work.

### Security

- A `wp_texy_policy` filter can only narrow the policy; broadening attempts are rejected.

## [0.0.3] - 2026-12-11

### Added

- `render_config` context key for `wp_texy_render()`; the API now uses plugin settings by default.
- Multisite cleanup in `uninstall.php` (`switch_to_blog()` over all sites).
- `readme.txt`, `LICENSE`, `CHANGELOG.md` and directory `index.php` files.
- Test bootstrap with `ABSPATH` and WordPress hook stubs.
- `Profiles::VERSION` is part of the stored policy version.

### Changed

- Version bumped to 0.0.3.
- `ARCHITECTURE.md` was synchronized with the implementation.

### Fixed

- `Settings` normalizes boolean values from JSON import (`0`, `"false"`, `"off"`).
- `Cache::bumpEpoch()` is monotonic even within the same second.
- `the_content` renders the filtered `$content`, so `<!--more-->` and `<!--nextpage-->` keep working.
- Cached HTML keeps backslashes (`wp_slash()` on save); cache format version bumped to 2.
- Cache rebuild warms the cache even when the policy snapshot is unchanged.
- Typography filters removed for a Texy post are applied manually to other content on the page.
- Archive and excerpt rendering falls back safely instead of throwing.
- Invalid UTF-8 is preserved as U+FFFD in fallback output.

### Security

- Password-protected posts are no longer rendered from `post_content`; the password form is preserved.
- KSES is disabled only for Texy post types, with a nonce bound to the specific post.

## [0.0.2] - 2026-12-07

### Added

- Initial public version: Texy! engine integration, security profiles, HTML/URL policies, policy snapshots, render cache, settings page and WP-CLI cache commands.
