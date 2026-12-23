<?php

declare(strict_types=1);

namespace WpTexy;

use Texy\HtmlPolicy;
use Texy\Node;
use Texy\Nodes\DocumentNode;
use Texy\Nodes\HtmlElementNode;
use Texy\Nodes\HtmlTagNode;
use Texy\TraverseAction;
use Texy\UrlPolicy;

/**
 * Enforces the HTML and URL policy on raw HTML attributes.
 *
 * Texy's HtmlPolicy applies allowedClasses/allowedStyles only to syntax
 * modifiers, not to attributes of raw HTML tags, and the URL policy knows
 * only its fixed set of URL attributes. The translator's attribute denylist
 * covers the non-trusted profiles, but a policy can also arrive through a
 * filter or a custom syntax with a wide allowedTags. This pass therefore
 * walks the HtmlTagNode/HtmlElementNode tree again after HtmlSanitizePass
 * (passes added in Policy::applyTo() run in the Transform stage, after the
 * built-in document passes) and removes whatever the policy does not allow,
 * for every profile including trusted.
 *
 * Event attributes (`on*`) and `srcdoc` are removed for every non-trusted
 * policy, so a wide allowedTags cannot reopen them; for trusted authors
 * (unfiltered_html) they are intentional, like the rest of their raw HTML.
 * `ping` is removed unconditionally, trusted included: it makes the
 * browser report clicks to an arbitrary address, which has no place in
 * post content.
 *
 * `srcset` is checked candidate by candidate: Texy hands the whole value
 * to the URL policy, which only sees the scheme at the start, so a
 * forbidden scheme as a later candidate would pass. One forbidden
 * candidate removes the whole attribute.
 */
final class HtmlAttributePolicyPass
{
    /**
     * URL attributes the Texy URL policy does not know, with their category.
     * Relative URLs pass in both categories.
     *
     * @var array<string, 'link'|'image'>
     */
    private const URL_ATTRIBUTES = [
        'action' => 'link',
        'archive' => 'link',
        'background' => 'image',
        'classid' => 'link',
        'codebase' => 'link',
        'data' => 'image',
        'formaction' => 'link',
        'icon' => 'image',
        'longdesc' => 'link',
        'manifest' => 'link',
        'poster' => 'image',
        'profile' => 'link',
        'usemap' => 'link',
        'xlink:href' => 'link',
        'xmlns' => 'link',
    ];

    public function __construct(
        private readonly HtmlPolicy $htmlPolicy,
        private readonly UrlPolicy $urlPolicy,
        private readonly bool $trusted,
    ) {
    }

    public function process(DocumentNode $document): void
    {
        $document->traverse(function (Node $node): ?TraverseAction {
            if ($node instanceof HtmlTagNode || $node instanceof HtmlElementNode) {
                $this->sanitizeAttributes($node->attributes);
            }

            return null;
        });
    }

    /**
     * @param array<string, string|bool|null> $attributes
     */
    private function sanitizeAttributes(array &$attributes): void
    {
        foreach ($attributes as $rawName => $value) {
            $name = strtolower((string) $rawName);

            if ($name === 'ping') {
                unset($attributes[$rawName]);
                continue;
            }

            if (!$this->trusted && ($name === 'srcdoc' || str_starts_with($name, 'on'))) {
                unset($attributes[$rawName]);
                continue;
            }

            if ($name === 'class') {
                $this->sanitizeClasses($attributes, $rawName, $value);
                continue;
            }

            if ($name === 'id') {
                $this->sanitizeId($attributes, $rawName, $value);
                continue;
            }

            if ($name === 'style') {
                // An allowlist of styles cannot be applied to a raw style
                // attribute value, so anything but true removes it.
                if ($this->htmlPolicy->allowedStyles !== true) {
                    unset($attributes[$rawName]);
                }

                continue;
            }

            if ($name === 'srcset') {
                if (!is_string($value) || !$this->srcsetAllowed($value)) {
                    unset($attributes[$rawName]);
                }

                continue;
            }

            if (isset(self::URL_ATTRIBUTES[$name])) {
                if (!is_string($value)) {
                    unset($attributes[$rawName]);
                    continue;
                }

                $allowed = self::URL_ATTRIBUTES[$name] === 'image'
                    ? $this->urlPolicy->isImageAllowed($value)
                    : $this->urlPolicy->isLinkAllowed($value);

                if (!$allowed) {
                    unset($attributes[$rawName]);
                }
            }
        }
    }

    /**
     * Every candidate URL of a srcset must pass the image URL policy.
     *
     * Candidates are parsed the WHATWG way: a URL runs to the next
     * whitespace (so a data URI keeps its comma), trailing commas end a
     * candidate without descriptors, otherwise descriptors run to the
     * next comma. Splitting on commas would tear data URIs apart.
     */
    private function srcsetAllowed(string $value): bool
    {
        $length = strlen($value);
        $pos = 0;
        $found = false;

        while ($pos < $length) {
            while ($pos < $length && (ctype_space($value[$pos]) || $value[$pos] === ',')) {
                $pos++;
            }

            if ($pos >= $length) {
                break;
            }

            $start = $pos;

            while ($pos < $length && !ctype_space($value[$pos])) {
                $pos++;
            }

            $url = rtrim(substr($value, $start, $pos - $start), ',');

            if ($url === substr($value, $start, $pos - $start)) {
                // Descriptors follow; they run to the next comma.
                while ($pos < $length && $value[$pos] !== ',') {
                    $pos++;
                }
            }

            if ($url === '' || !$this->urlPolicy->isImageAllowed($url)) {
                return false;
            }

            $found = true;
        }

        return $found;
    }

    /**
     * @param array<string, string|bool|null> $attributes
     */
    private function sanitizeClasses(array &$attributes, string $name, string|bool|null $value): void
    {
        if ($this->htmlPolicy->allowedClasses === false) {
            unset($attributes[$name]);
            return;
        }

        if (!is_array($this->htmlPolicy->allowedClasses)) {
            return;
        }

        if (!is_string($value)) {
            unset($attributes[$name]);
            return;
        }

        $classes = preg_split('/\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY);
        $classes = array_values(array_filter(
            is_array($classes) ? $classes : [],
            fn (string $class): bool => $this->htmlPolicy->isClassAllowed($class),
        ));

        if ($classes === []) {
            unset($attributes[$name]);
        } else {
            $attributes[$name] = implode(' ', $classes);
        }
    }

    /**
     * @param array<string, string|bool|null> $attributes
     */
    private function sanitizeId(array &$attributes, string $name, string|bool|null $value): void
    {
        if ($this->htmlPolicy->allowedClasses === false) {
            unset($attributes[$name]);
            return;
        }

        if (!is_array($this->htmlPolicy->allowedClasses)) {
            return;
        }

        if (!is_string($value) || !$this->htmlPolicy->isIdAllowed(trim($value))) {
            unset($attributes[$name]);
        }
    }
}
