<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;
use LogicException;
use Texy\Texy;

/**
 * Translates WordPress settings and permissions
 * into Texy 4.x configuration.
 *
 * Steps:
 * 1. getWordPressConfig() – fetches WordPress settings (context + author).
 * 2. translate()         – translates the settings into Texy configuration.
 * 3. setTexyConfig()     – applies the configuration to a Texy instance.
 *
 * The context (`post`, `comment`, …) determines which KSES whitelist is
 * used. The author determines whether `unfiltered_html` applies. Without an
 * author, the current user is used; at render time the content author is
 * always passed.
 */
final class WpToTexyConfigTranslator
{
    /**
     * Tags that have no business in a non-trusted author's Texy content.
     *
     * KSES allows form elements (they are part of
     * `wp_kses_allowed_html('post')`), but in Texy source they are almost
     * always a mistake. The rest are not in the default KSES whitelist; if
     * the `wp_kses_allowed_html` filter added them, Texy does not check
     * attribute values by protocol for these tags the way KSES does
     * (`<object data>`, `<iframe srcdoc>`, `<meta http-equiv="refresh">`…),
     * so they would pass without value checks. They are therefore never
     * carried over.
     */
    private const FORBIDDEN_TAGS = [
        // Forms.
        'form', 'input', 'textarea', 'button', 'select', 'option',
        'optgroup', 'fieldset', 'legend', 'label', 'datalist', 'output',
        'keygen', 'isindex',
        // Active and embedded content, redirects, foreign documents.
        'script', 'style', 'iframe', 'object', 'embed', 'applet',
        'meta', 'link', 'base', 'frame', 'frameset', 'portal',
        'fencedframe', 'svg', 'math', 'template', 'noscript', 'title',
        'head', 'body', 'html', 'xmp', 'noembed', 'noframes', 'plaintext',
    ];

    /**
     * Attributes a non-trusted author must not write even via raw HTML.
     *
     * `allowedClasses`/`allowedStyles = false` in Texy guards only syntax
     * modifiers, not attributes in raw HTML. Without this ban, an author
     * could overlay the site interface with arbitrary `style` and mimic
     * admin elements with arbitrary `id`/`class`, even though WordPress
     * filters `style` values and the Texy policy forbids classes and styles.
     *
     * The rest are attributes whose values Texy does not check by protocol
     * the way KSES does: `srcdoc` carries a whole HTML document,
     * `poster`/`data` and other URL attributes would pass even with a
     * `javascript:`/`data:` scheme, and `formaction`/`ping`/`action` point
     * outside the post content. `href`/`src` are not here: the Texy URL
     * policy checks those.
     */
    private const FORBIDDEN_ATTRIBUTES = [
        'class', 'id', 'style',
        'srcdoc', 'formaction', 'ping', 'action', 'poster', 'data',
        'background', 'longdesc', 'usemap', 'profile', 'manifest',
        'code', 'codebase', 'archive', 'classid', 'dynsrc', 'lowsrc',
        'icon', 'xlink:href',
    ];

    /**
     * Fetches the author's permissions and the list of allowed HTML tags
     * for the given KSES context.
     *
     * @return array{unfiltered_html: bool, allowed_html: array<string, mixed>}
     */
    public function getWordPressConfig(?int $userId = null, string $context = 'post'): array
    {
        if (!function_exists('wp_kses_allowed_html')) {
            throw new LogicException('WordPress API is not available.');
        }

        if ($userId === null && !function_exists('current_user_can')) {
            throw new LogicException('WordPress API is not available.');
        }

        if ($userId !== null && !function_exists('user_can')) {
            throw new LogicException('WordPress API is not available.');
        }

        $unfilteredHtml = $userId === null
            ? current_user_can('unfiltered_html')
            : user_can($userId, 'unfiltered_html');

        return [
            'unfiltered_html' => $unfilteredHtml,
            'allowed_html' => wp_kses_allowed_html($context),
        ];
    }

    /**
     * Translates WordPress configuration into Texy configuration.
     *
     * `allowedSyntax` is only a supplement for `setTexyConfig()` (raw HTML);
     * the profile syntax map is built by `Profiles` based on capability.
     *
     * @param array<string, mixed> $wordpressConfig
     * @return array{
     *     allowedSyntax: array<string, bool>,
     *     allowedTags: bool|array<string, bool|list<string>>,
     *     allowedClasses: bool,
     *     allowedStyles: bool
     * }
     */
    public function translate(array $wordpressConfig): array
    {
        if (
            !isset($wordpressConfig['unfiltered_html'])
            || !is_bool($wordpressConfig['unfiltered_html'])
        ) {
            throw new InvalidArgumentException(
                'Missing valid information about the unfiltered_html permission.',
            );
        }

        if (
            !isset($wordpressConfig['allowed_html'])
            || !is_array($wordpressConfig['allowed_html'])
        ) {
            throw new InvalidArgumentException(
                'Missing a valid list of allowed HTML.',
            );
        }

        // A user with unfiltered_html may use arbitrary HTML,
        // and WordPress does not restrict their classes or styles.
        if ($wordpressConfig['unfiltered_html']) {
            $allowedTags = true;
            $allowedClasses = true;
            $allowedStyles = true;
        } else {
            $allowedTags = $this->translateAllowedTags($wordpressConfig['allowed_html']);
            $allowedClasses = false;
            $allowedStyles = false;
        }

        return [
            'allowedSyntax' => [
                'html/tag' => true,
            ],
            'allowedTags' => $allowedTags,
            'allowedClasses' => $allowedClasses,
            'allowedStyles' => $allowedStyles,
        ];
    }

    /**
     * Returns only the list of allowed HTML tags for the given context
     * and author.
     *
     * @return bool|array<string, bool|list<string>>
     */
    public function allowedTagsFor(string $context = 'post', ?int $userId = null): bool|array
    {
        $config = $this->translate($this->getWordPressConfig($userId, $context));

        return $config['allowedTags'];
    }

    /**
     * Allowed HTML tags for an author without `unfiltered_html`.
     *
     * Unlike allowedTagsFor(), it does not ask about any specific user;
     * it serves as the ceiling of the `author` profile when checking a
     * stored snapshot.
     *
     * @return array<string, list<string>>
     */
    public function allowedTagsWithoutUnfilteredHtml(string $context = 'post'): array
    {
        if (!function_exists('wp_kses_allowed_html')) {
            throw new LogicException('WordPress API is not available.');
        }

        return $this->translateAllowedTags(wp_kses_allowed_html($context));
    }

    /**
     * Applies the translated configuration to a Texy instance.
     *
     * An unknown syntax is an error, not silently ignored: a typo in a
     * profile would otherwise mean that "nothing happened".
     *
     * @param array{
     *     allowedTags: bool|array<string, bool|list<string>>,
     *     allowedClasses?: bool|list<string>,
     *     allowedStyles?: bool|list<string>,
     *     allowedSyntax?: array<string, bool>
     * } $texyConfig
     */
    public function setTexyConfig(Texy $texy, array $texyConfig): void
    {
        if (
            !array_key_exists('allowedTags', $texyConfig)
            || (
                !is_bool($texyConfig['allowedTags'])
                && !is_array($texyConfig['allowedTags'])
            )
        ) {
            throw new InvalidArgumentException('Invalid allowedTags configuration.');
        }

        if (isset($texyConfig['allowedSyntax'])) {
            if (!is_array($texyConfig['allowedSyntax'])) {
                throw new InvalidArgumentException('Invalid allowedSyntax configuration.');
            }

            foreach ($texyConfig['allowedSyntax'] as $key => $value) {
                if (!is_string($key) || !is_bool($value)) {
                    throw new InvalidArgumentException(
                        'An allowedSyntax entry must be of type syntax => bool.',
                    );
                }

                if (!array_key_exists($key, $texy->allowedSyntax)) {
                    throw new InvalidArgumentException(sprintf(
                        'Unknown Texy syntax "%s".',
                        $key,
                    ));
                }

                $texy->allowedSyntax[$key] = $value;
            }
        }

        $texy->htmlPolicy->allowedTags = $texyConfig['allowedTags'];
        // Missing rules close, never open.
        $texy->htmlPolicy->allowedClasses = $texyConfig['allowedClasses'] ?? false;
        $texy->htmlPolicy->allowedStyles = $texyConfig['allowedStyles'] ?? false;
    }

    /**
     * Runs the whole process: WordPress → translation → Texy.
     */
    public function configure(Texy $texy, string $context = 'post', ?int $userId = null): void
    {
        $wordpressConfig = $this->getWordPressConfig($userId, $context);

        $texyConfig = $this->translate($wordpressConfig);

        $this->setTexyConfig($texy, $texyConfig);
    }

    /**
     * Translates the list of allowed HTML tags and attributes.
     *
     * Beware the opposite semantics of the value `true`: in WordPress KSES,
     * `'b' => true` means a tag without attributes, while in Texy
     * `allowedTags` it means a tag with all attributes. The translation
     * therefore converts `true` to an empty list and discards a global
     * `'*' => true` entirely; otherwise, for example, `<b onclick="...">`
     * from the `comment` context would pass.
     *
     * @param array<array-key, mixed> $allowedHtml
     * @return array<string, list<string>>
     */
    private function translateAllowedTags(array $allowedHtml): array
    {
        $translated = [];

        // Global attributes that apply to all tags.
        if (isset($allowedHtml['*'])) {
            $globalAttributes = $this->translateAttributes($allowedHtml['*']);

            if ($globalAttributes !== []) {
                $translated['*'] = $globalAttributes;
            }
        }

        foreach ($allowedHtml as $tag => $attributes) {
            if (
                !is_string($tag)
                || $tag === '*'
                || in_array($tag, self::FORBIDDEN_TAGS, true)
                || preg_match('/^[a-z][a-z0-9:-]*$/D', $tag) !== 1
            ) {
                continue;
            }

            $translated[$tag] = array_values(
                array_unique($this->translateAttributes($attributes)),
            );
        }

        return $translated;
    }

    /**
     * Translates the attributes of a single HTML tag.
     *
     * WordPress can also define specific allowed values for an attribute.
     * Texy allowedTags cannot express those, so such attributes are not
     * allowed. The value `true` for a whole tag means "without attributes"
     * in WordPress, i.e. an empty list.
     *
     * @return list<string>
     */
    private function translateAttributes(mixed $attributes): array
    {
        if (!is_array($attributes)) {
            return [];
        }

        $translated = [];

        foreach ($attributes as $attribute => $allowed) {
            if (
                is_string($attribute)
                && preg_match('/^[a-z][a-z0-9:_-]*$/D', $attribute) === 1
                && !in_array($attribute, self::FORBIDDEN_ATTRIBUTES, true)
                // on* attributes are event handlers; a non-trusted author
                // must not get them even if a filter adds them to KSES.
                && !str_starts_with($attribute, 'on')
                && $allowed === true
            ) {
                $translated[] = $attribute;
            }
        }

        return $translated;
    }
}
