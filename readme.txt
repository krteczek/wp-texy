=== WP Texy! ===
Contributors: krteczek
Tags: texy, markup, typography, content, czech
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 0.2.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Text-to-HTML processing with Texy! for WordPress: engine, security profiles and safe mode.

== Description ==

WP Texy! lets authors write content in the Texy! 4 syntax. The Texy source is stored separately in `post_content_filtered` and `post_content` holds safe fallback HTML rendered under the author's policy, so the original text is never lost and deactivation is not a security risk.

The plugin provides:

* three security profiles derived from WordPress capabilities (`guest`, `author`, `trusted`),
* HTML and URL policies enforced by the Texy engine,
* a per-post policy snapshot that can only narrow the author's current permissions (and, when the content changes, the permissions of the user saving it), so rendering does not silently change when the plugin or site policy changes and revoked rights apply immediately,
* a fingerprint-based render cache with explicit invalidation,
* Texy rendering for term descriptions (all taxonomies) and RSS excerpts, with opt-in Texy rendering for comments (including escaped code blocks for visitors),
* an admin settings page and WP-CLI commands for cache maintenance,
* a small public API: `wp_texy_policy()`, `wp_texy_effective_policy()`, `wp_texy_render()`, `wp_texy_source()` and `wp_texy_config()`.

WP Texy! works without any editor plugin. Editor integrations are separate projects that consume its public API; WP Texy! does not know or depend on a specific editor.

Requirements: WordPress 7.x, minimum 7.0, PHP 8.4 or newer and the PHP mbstring extension (required by Texy; checked at startup). WordPress 6.x and 8.x are not supported and are refused at startup; beta and RC builds of the 7.x series are accepted.

== Third-party software ==

WP Texy! bundles the Texy! text-to-HTML engine.

* Project: Texy!
* Author: David Grudl
* Version: 4.0.1
* License: BSD-3-Clause (also available under GPL-2.0-only or GPL-3.0-only)
* Project URL: https://github.com/dg/texy
* License text: `vendor/texy/texy/license.md`

== Installation ==

1. Upload the `wp-texy` directory to `/wp-content/plugins/`, or install the release ZIP through *Plugins → Add New*.
2. Activate the plugin through the *Plugins* screen. The site must run WordPress 7.x (at least 7.0), PHP 8.4 or newer and have the PHP mbstring extension enabled.
3. Posts and pages, term descriptions, typography and hyphenation are processed as Texy by default. Go to *Settings → WP Texy!* (or the *Settings* link on the *Plugins* screen) to change each of these separately, and to opt in to Texy comments.
4. Write content in the Texy! syntax. The plugin disables the block editor and TinyMCE for Texy post types, so the source stays intact.

Release ZIPs already contain the production `vendor/` directory. When deploying from a source checkout, run `composer install --no-dev --optimize-autoloader` before packaging; the plugin requires PHP 8.4 or newer.

== Frequently Asked Questions ==

= Which WordPress versions are supported? =

WordPress 7.x only. The minimum supported version is WordPress 7.0; the plugin is tested up to WordPress 7.2. Beta and RC builds of the 7.x series are accepted. WordPress 6.x and 8.x are refused at startup with an admin notice. While the plugin stays active, an emergency sanitizer still runs in that case, so legacy Texy content and excerpts are passed through the standard post KSES instead of being printed as raw HTML.

= What happens if I deactivate the plugin? =

Nothing dangerous. The Texy source is stored in `post_content_filtered`, which WordPress never prints, and `post_content` holds safe HTML rendered from the source and passed through `wp_kses_post()`. Without the plugin, WordPress prints that HTML. The only exception is a legacy post created before this storage model whose source still sits in `post_content`; convert those first with `wp texy migrate-filtered --apply` (without `--apply` it only lists them). Uninstalling keeps the `_wp_texy` flag, the policy snapshot and the source on purpose, so a reinstall finds them intact; only settings and the rendered-HTML cache are deleted.

= Does it work with Gutenberg? =

The block editor is disabled for post types configured as Texy, because it would reinterpret the Texy source as blocks. Other post types keep their normal editor.

= Where is the content stored? =

The Texy source is stored in `post_content_filtered`; `post_content` holds safe fallback HTML with the `<!--more-->`/`<!--nextpage-->` markers kept, so teasers, pagination, search and RSS work with or without the plugin. While the plugin runs, output is rendered from the source under the current policy and cached in post meta (`_wp_texy_html`). An edit of `post_content` from outside (REST, WP-CLI, another plugin) is overwritten by HTML regenerated from the stored source — write the source through the editor or the REST field `texy_source` instead (reading it requires the `edit_post` capability; `content.raw` stays safe HTML).

= What happens to posts that are not marked as Texy? =

They are left untouched and keep the standard WordPress rendering.

= Can visitors post code in comments? =

Yes, once you opt in. Texy comments are off by default because comments are visitor content; enable them under *Settings → WP Texy!* → *Process comments as Texy*. Each feature there can be switched on or off separately.

Visitors then write under the strict `guest` profile: basic formatting, links, every list type (bulleted, decimal, Roman, alphabetical and definition lists), quotes and code blocks, but no tables, images, headings or raw HTML. Both code syntaxes work:

```
```php
<?php echo "<script>alert(1)</script>";
```
```

and

```
/--code javascript
const x = "</script>";
\--
```

The code is escaped, never executed: the output is `<pre class="language-php"><code>&lt;?php …</code></pre>`. WP Texy! does not colour the code itself; the `language-*` class is there for your theme or editor integration to highlight. Guest sources (comments and term descriptions) longer than 16 KiB are printed escaped as plain text instead of being rendered.

To adjust what guests may use, filter the profile syntax map with `wp_texy_grants`, for example to take code blocks away again:

```
add_filter( 'wp_texy_grants', static function ( array $grants ): array {
    foreach ( [ 'fenced-code', 'blocks', 'block/code', 'block/pre' ] as $syntax ) {
        $grants['guest'][ $syntax ] = false;
    }
    return $grants;
} );
```

Mind the trap: `block/code` alone does nothing without `blocks`, because the parent syntax drives all delimited blocks. The same applies in reverse when adding delimited syntaxes to a profile that does not have them.

= Can I use the API from another plugin? =

Yes:

`$html = wp_texy_render( $source, [ 'author_id' => $author_id ] );`

Without an author the strictest `guest` profile is used. Add `post_id` to use the stored policy snapshot for a post. The optional `render_config` context key accepts a `WpTexy\RenderConfig` instance; `wp_texy_config()` returns a generic editor configuration, including `comments`/`terms` (whether the owner enabled Texy comments and term descriptions), `excerpt_words` and `guest_source_limit` (the byte ceiling above which guest content is printed escaped instead of rendered).

To read a post's Texy source from another plugin, use `wp_texy_source( $post_id )`: it returns the source (also for a legacy unmigrated post) or `null` for a missing or non-Texy post, never the fallback HTML. The source may contain hidden notes, so check authorization before showing it to anyone.

For an editor preview, use `wp_texy_effective_policy( $post_id, $saver_id )`: it returns the intersection of the post policy (author and stored snapshot) and the policy of the user saving or previewing, built the same way as when the snapshot is stored on save. Do not intersect two `wp_texy_policy()` calls yourself — a `wp_texy_policy` filter narrowing by `saver_id` would then apply on save but not in the preview. Invalid IDs and errors fail closed to the strictest policy.

== Changelog ==

= 0.2.3 =
* Added: brand assets (icon and banner, SVG and PNG) included in the plugin ZIP.

= 0.2.2 =
* Fixed: the admin comment reply box on the post screen no longer shows HTML QuickTags when Texy comments are enabled; the reply is Texy source like any other comment.

= 0.2.1 =
* Fixed: named Texy links (`"text":https://…`) now parse in guest comments; the guest profile was missing the quoted-phrase syntax they need, so only the bare URL autolinked. Profile definition version bumped to 6.

= 0.2.0 =
* Fixed: a PHP code block in a Texy comment or term description survives saving whole; KSES no longer eats the beginning of a `<?php` block or double-escapes arrows, and code samples show `<?php`, `->`, `?>` and `<script>` exactly as written.
* Fixed: text between forbidden atomic HTML tags (`textarea`, `script`, `iframe`, ...) in a Texy comment or term description no longer disappears on save.
* Fixed: a pending comment preview keeps its Texy formatting, with links unwrapped to plain text so an unapproved comment gains no clickable spam link.
* Changed: the Texy source now lives in `post_content_filtered` and `post_content` holds safe fallback HTML, so deactivation is no longer a security risk and search/RSS see finished HTML. Legacy posts convert on their next save or via `wp texy migrate-filtered [--apply]` (dry-run by default, idempotent). New REST field `texy_source` for editor integrations.
* Fixed: revisions and autosaves keep the Texy source whole in `post_content_filtered`, so restoring a revision or previewing an autosave no longer loses HTML code samples.
* Security: KSES is never disabled; only the Texy source in `post_content_filtered` is restored for Texy posts. Uninstall keeps the flag, snapshot and source; multisite uninstall cleans derived data on every site.
* Fixed: a snapshot disabling a custom syntax of a deactivated extension no longer breaks rendering; wildcard policy intersection keeps built-in syntaxes enabled by either side; malformed snapshot attribute lists read as the strictest policy; previews no longer write the render cache.
* Fixed: startup now checks the PHP mbstring extension Texy requires (the release ZIP bundles `vendor/`, so Composer cannot check it on the target server); without it the plugin refuses to boot with an admin notice instead of rendering fallbacks.
* Security: a programmatic save without a current user (cron, import) now narrows the policy snapshot as a guest saver, exactly as `wp_texy_effective_policy( $post_id, 0 )` reports; a trusted snapshot no longer survives a content change saved without a user.
* Security: every `srcset` candidate is checked against the image URL policy; a forbidden scheme as a later candidate (`data:`, `javascript:`) removes the whole attribute. Cache format bumped to 7.
* Fixed: the terms setting is labelled as term descriptions of all taxonomies, which is what it always processed; the cache record cap now applies to the serialized JSON record, and the settings page warns that removing a post type does not unflag existing Texy posts.
* Added: `wp_texy_config()` also returns `comments`, `terms`, `excerpt_words` and `guest_source_limit`, so an editor integration can tell whether Texy comments are enabled and match its byte counter to the guest render cap without reading the plugin settings.
* Added: `wp_texy_source( $post_id )` returns a post's Texy source for server-side integrations (null for missing or non-Texy posts); the migration command now reports posts whose conversion failed and retries them on the next run.
* Added: `wp_texy_effective_policy( $post_id, $saver_id )` returns the intersection of the post policy and the saver's policy for editor previews, so a `wp_texy_policy` filter narrowing by `saver_id` applies in the preview exactly as on save.
* Security: policy intersection now intersects URL schemes too, so an author saving or previewing a trusted post no longer keeps the trusted-only `ftp` scheme; a filter may genuinely narrow the scheme list, and an unparseable scheme pattern fails closed to no schemes.
* Changed: after activation Texy runs for the site owner's own content by default — post types `post` and `page`, term descriptions, typography and hyphenation; comments stay opt-in (off by default). Every feature can be switched separately in settings, and the Plugins screen links to the settings page.
* Changed: user-facing strings are English in the source with a bundled Czech translation (settings, meta box, WP-CLI, startup notices), so the plugin can be translated on WordPress.org; Czech remains available out of the box; code comments are English as well.
* Added: the `guest` profile includes code blocks (`FencedCode`, `Delimited` + `DelimitedCode`, `DelimitedPre`), so visitors can post escaped PHP/JavaScript/HTML examples in comments once comments are enabled; raw HTML stays forbidden for guests. Profile definition version bumped to 4.
* Security: the policy snapshot is narrowed by the user saving changed content as well as by the post author, so an editor without `unfiltered_html` cannot store a script in a trusted post and have it rendered with the author's rights; a narrower snapshot is preserved across cache rebuilds and saves that do not change the content.
* Security: when the plugin cannot boot (unsupported WordPress/PHP version or missing `vendor/`), an emergency sanitizer passes legacy Texy content and excerpts through `wp_kses_post()` instead of printing the raw source.
* Security: the KSES-to-Texy translator no longer copies `'tag' => true` verbatim (in WordPress it means "no attributes", in Texy "all attributes"), and untrusted authors can no longer write arbitrary `class`, `id`, `style` or `on*` attributes in raw HTML.
* Security: a render pass enforces the class/style and URL policy on raw HTML attributes for every profile, including trusted — URL attributes Texy does not check itself (`poster`, `longdesc`, `data`, …) are validated, so `poster="javascript:…"` no longer passes; `on*` attributes and `srcdoc` are removed for non-trusted policies and `ping` for everyone. Cache format bumped to 6.
* Security: content that cannot be derived from the stored Texy source is passed through `wp_kses_post()`, KSES is no longer disabled for `excerpt_save_pre`, and explicit Texy excerpts are sanitized in `get_the_excerpt()`.
* Fixed: exceptions outside the Texy render itself no longer turn output into a 500 or raw HTML; output fails closed to the escaped source and `wp_texy_policy()`/`wp_texy_config()` return safe strict defaults on error.
* Fixed: the render cache holds several fingerprint slots per post instead of one, error fallbacks are never cached as successful HTML, and cache rebuild counts only posts that actually end up with valid cached HTML.
* Changed: the `author` profile no longer includes the `HtmlComment` syntax; render cache format bumped to 4.
* Changed: the processed Texy source limit is lowered from 1 MiB to 160 KiB, matching Texyla; a longer source fails closed to the escaped source instead of rendering (saving and editing are unaffected).
* Changed: CI runs on PHP 8.4/8.5/8.6 with integration tests against pinned WordPress 7.0 and 7.2, and the release workflow depends on the full CI checks before publishing.

= 0.1.0 =
* Added: Texy rendering for comments and category/tag descriptions (opt-in settings).
* Added: `the_excerpt_rss` rendering and feed typography.
* Added: `wp_texy_config()`, `post_id` snapshot context, `wp_texy_policy` narrowing filter, `wp_texy_grants` and `wp_texy_syntaxes`.
* Added: integration test suite and GitHub Actions CI.
* Changed: minimum supported versions are WordPress 7.0 and PHP 8.4; the plugin checks both at startup.
* Changed: architecture documentation merged into one file; changelog follows Keep a Changelog.

= 0.0.3 =
* Fixed: password-protected posts are no longer rendered from `post_content`; the password form is preserved.
* Fixed: `the_content` uses the filtered `$content`, so `<!--more-->` and `<!--nextpage-->` keep working.
* Fixed: cached HTML keeps backslashes (stored through `wp_slash()`); cache format version bumped.
* Fixed: KSES is disabled only for Texy post types, with a per-post nonce.
* Fixed: cache rebuild warms the cache even when the policy is unchanged.
* Fixed: typography filters removed for a Texy post are applied manually to other content on the page.
* Fixed: archive/excerpt rendering falls back safely instead of throwing.
* Fixed: invalid UTF-8 is preserved as U+FFFD in fallback output.
* Added: test bootstrap with `ABSPATH` and WordPress hook stubs; 93 tests.
* Added: multisite cleanup in `uninstall.php`.
* Added: `readme.txt`, `LICENSE` and `CHANGELOG.md`.

= 0.0.2 =
* Initial public version.
