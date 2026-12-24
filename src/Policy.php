<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;
use Texy\Texy;

/**
 * Immutable security policy for a single author.
 *
 * A policy is plain data: which Texy syntaxes the author may use, what HTML
 * they may write directly, and which URL schemes may appear in the output.
 * It is applied to a Texy instance only at render time, so the same content
 * always renders the same way — regardless of who is looking at it.
 *
 * Policies are versioned. Changing their content means a new version;
 * the version stored with a post is never rewritten to the "current"
 * definition.
 */
final class Policy
{
    /** Policy format version. A change invalidates the cache. */
    public const VERSION = 2;

    public const LINK_SCHEMES = '~https?:|mailto:~A';

    public const IMAGE_SCHEMES = '~https?:~A';

    /** Scheme pattern allowing no scheme at all (relative URLs still pass in Texy). */
    private const NO_SCHEMES = '~(?!)~A';

    /** @var list<string>|null */
    private static ?array $builtinSyntaxes = null;

    /**
     * Built-in Texy syntaxes; the `*` wildcard covers only these.
     *
     * @return list<string>
     */
    private static function builtinSyntaxes(): array
    {
        if (self::$builtinSyntaxes === null) {
            self::$builtinSyntaxes = array_keys((new Texy())->allowedSyntax);
        }

        return self::$builtinSyntaxes;
    }

    /** @var bool|array<string, bool|list<string>> */
    public readonly bool|array $allowedTags;

    /** @var bool|list<string> */
    public readonly bool|array $allowedClasses;

    /** @var bool|list<string> */
    public readonly bool|array $allowedStyles;

    /**
     * @param array<string, bool>                   $allowedSyntax Syntax => enabled map; key '*' = all.
     * @param bool|array<string, bool|list<string>> $allowedTags  true = everything, false = nothing, otherwise tag => attributes.
     * @param bool|list<string>                     $allowedClasses
     * @param bool|list<string>                     $allowedStyles
     * @param bool                                  $linkNoFollow  Links get rel="nofollow". Disabled only
     *                                                             for a trusted author.
     */
    public function __construct(
        public readonly string $id,
        public readonly array $allowedSyntax,
        bool|array $allowedTags,
        bool|array $allowedClasses = false,
        bool|array $allowedStyles = false,
        public readonly string $linkSchemes = self::LINK_SCHEMES,
        public readonly string $imageSchemes = self::IMAGE_SCHEMES,
        public readonly int $version = self::VERSION,
        public readonly bool $linkNoFollow = true,
    ) {
        // An empty array means the same as false; a single canonical form
        // keeps the policy fingerprint stable across snapshots and intersections.
        $this->allowedTags = $allowedTags === [] ? false : $allowedTags;
        $this->allowedClasses = $allowedClasses === [] ? false : $allowedClasses;
        $this->allowedStyles = $allowedStyles === [] ? false : $allowedStyles;
    }

    /**
     * Is this the trusted (unfiltered_html) policy?
     *
     * The signal is the profile id together with disabled nofollow, which
     * only the trusted profile has. `allowedTags === true` alone is not
     * enough: a policy arriving through a filter or a custom syntax may
     * carry a wide allowedTags without being trusted. The conjunction
     * cannot be forged for a non-trusted author either — the narrowing
     * validation (isSubsetOf()) rejects disabled nofollow against a base
     * policy that requires it, and intersecting with a non-trusted policy
     * re-enables nofollow and drops the trusted id.
     */
    public function isTrusted(): bool
    {
        return $this->id === Profiles::TRUSTED && !$this->linkNoFollow;
    }

    /**
     * Applies the policy to a Texy instance. Anything the policy does not
     * explicitly allow stays forbidden (fail closed).
     */
    public function applyTo(Texy $texy): void
    {
        $syntax = $this->allowedSyntax;
        $allowAll = ($syntax['*'] ?? false) === true;
        unset($syntax['*']);

        $builtin = array_flip(self::builtinSyntaxes());
        $allowed = [];

        foreach (array_keys($texy->allowedSyntax) as $name) {
            // The wildcard allows only built-in syntaxes; custom ones must be
            // explicitly in the policy map (typically via wp_texy_grants).
            $allowed[$name] = $allowAll && isset($builtin[$name]);
        }

        $texy->allowedSyntax = $allowed;

        foreach ($syntax as $name => $enabled) {
            if (!array_key_exists($name, $texy->allowedSyntax)) {
                // A syntax the snapshot disables may belong to an extension
                // that is no longer active; skipping it keeps the post
                // rendering instead of failing every view with the escaped
                // source. An unknown *enabled* syntax is still an error:
                // what it would do cannot be proven safe.
                if ($enabled === false) {
                    continue;
                }

                throw new InvalidArgumentException(sprintf(
                    'Unknown Texy syntax "%s" in policy "%s".',
                    $name,
                    $this->id,
                ));
            }

            $texy->allowedSyntax[$name] = $enabled;
        }

        $texy->htmlPolicy->allowedTags = $this->allowedTags;
        $texy->htmlPolicy->allowedClasses = $this->allowedClasses;
        $texy->htmlPolicy->allowedStyles = $this->allowedStyles;
        $texy->urlPolicy->linkPattern = $this->linkSchemes;
        $texy->urlPolicy->imagePattern = $this->imageSchemes;
        $texy->htmlOutput->linkNoFollow = $this->linkNoFollow;

        // HtmlPolicy filters raw HTML attributes by name only. The extra
        // pass enforces allowedClasses/allowedStyles and the URL policy on
        // raw HTML tags too, including tags no Texy syntax created. Passes
        // added here run after the built-in HtmlSanitizePass.
        $texy->addPass((new HtmlAttributePolicyPass(
            $texy->htmlPolicy,
            $texy->urlPolicy,
            $this->isTrusted(),
        ))->process(...));
    }

    /**
     * The same policy, but with link rules taken from another policy.
     *
     * URL schemes and nofollow are output security settings, not a
     * property of the content: they are never taken from a stored snapshot;
     * the current definition always applies.
     */
    public function withLinkPolicyOf(self $other): self
    {
        return new self(
            $this->id,
            $this->allowedSyntax,
            $this->allowedTags,
            $this->allowedClasses,
            $this->allowedStyles,
            $other->linkSchemes,
            $other->imageSchemes,
            $this->version,
            $other->linkNoFollow,
        );
    }

    /**
     * Is the syntax enabled in this policy? The wildcard covers only built-ins.
     *
     * @param list<string>|null $builtinSyntaxes
     */
    public function syntaxEnabled(string $name, ?array $builtinSyntaxes = null): bool
    {
        $builtinSyntaxes ??= self::builtinSyntaxes();

        if (($this->allowedSyntax['*'] ?? false) === true) {
            if (!in_array($name, $builtinSyntaxes, true)) {
                return $this->explicitlyEnabled($name);
            }

            return ($this->allowedSyntax[$name] ?? true) === true;
        }

        return ($this->allowedSyntax[$name] ?? false) === true;
    }

    /**
     * Is the syntax explicitly listed in the policy map?
     *
     * The `*` wildcard does not count here; it serves to allow custom
     * syntaxes only when an extension actually writes them into the grants.
     */
    public function explicitlyEnabled(string $name): bool
    {
        return ($this->allowedSyntax[$name] ?? false) === true;
    }

    /**
     * Is this policy equally or more restrictive than $other?
     *
     * Used to validate the `wp_texy_policy` filter and stored snapshots:
     * they may only narrow a policy, never widen it. URL scheme patterns
     * are compared as scheme sets (see parseSchemes()); a pattern that
     * cannot be parsed that way is a subset only of itself, never of a
     * different pattern. Links without nofollow are not more restrictive
     * than links with it.
     *
     * @param list<string>|null $builtinSyntaxes Built-in Texy syntaxes; the
     *        `*` wildcard may cover them, custom syntaxes must be explicit
     *        in $other.
     */
    public function isSubsetOf(self $other, ?array $builtinSyntaxes = null): bool
    {
        $builtinSyntaxes ??= self::builtinSyntaxes();
        $builtin = array_flip($builtinSyntaxes);

        foreach ($this->allowedSyntax as $name => $enabled) {
            if ($enabled !== true) {
                continue;
            }

            if ($name === '*') {
                if (($other->allowedSyntax['*'] ?? false) !== true) {
                    return false;
                }

                // The wildcard must not re-enable a syntax that other
                // explicitly disables.
                foreach ($other->allowedSyntax as $otherName => $otherEnabled) {
                    if ($otherName !== '*' && $otherEnabled === false && $this->syntaxEnabled($otherName)) {
                        return false;
                    }
                }

                continue;
            }

            if (isset($builtin[$name])) {
                if (!$other->syntaxEnabled($name)) {
                    return false;
                }
            } elseif (!$other->explicitlyEnabled($name)) {
                // A custom syntax must not pass through the wildcard alone.
                return false;
            }
        }

        if (!$this->tagsAreSubsetOf($other)) {
            return false;
        }

        if (!$this->listIsSubsetOf($this->allowedClasses, $other->allowedClasses)) {
            return false;
        }

        if (!$this->listIsSubsetOf($this->allowedStyles, $other->allowedStyles)) {
            return false;
        }

        if (!$this->linkNoFollow && $other->linkNoFollow) {
            return false;
        }

        return self::schemesAreSubsetOf($this->linkSchemes, $other->linkSchemes)
            && self::schemesAreSubsetOf($this->imageSchemes, $other->imageSchemes);
    }

    /**
     * Intersection of two policies: only what both allow is allowed.
     *
     * Used when rights must be narrowed by several sources at once
     * (author and saver, snapshot and current profile definition).
     * Unlike a mere subset comparison, the intersection never falls
     * back to the wider policy when two policies are incomparable.
     *
     * URL schemes are intersected as scheme sets too, so an author saving
     * a trusted post does not keep the trusted-only `ftp` scheme; a scheme
     * pattern that cannot be parsed into a set fails closed to no schemes
     * at all. Nofollow applies when either policy requires it.
     */
    public function intersect(self $other): self
    {
        $syntax = $this->intersectSyntax($other);
        $tags = self::intersectTags($this->allowedTags, $other->allowedTags);
        $classes = self::intersectList($this->allowedClasses, $other->allowedClasses);
        $styles = self::intersectList($this->allowedStyles, $other->allowedStyles);

        return new self(
            $this->intersectId($other, $syntax, $tags, $classes, $styles),
            $syntax,
            $tags,
            $classes,
            $styles,
            self::intersectSchemes($this->linkSchemes, $other->linkSchemes),
            self::intersectSchemes($this->imageSchemes, $other->imageSchemes),
            max($this->version, $other->version),
            $this->linkNoFollow || $other->linkNoFollow,
        );
    }

    /**
     * @return array<string, bool>
     */
    private function intersectSyntax(self $other): array
    {
        $thisWildcard = ($this->allowedSyntax['*'] ?? false) === true;
        $otherWildcard = ($other->allowedSyntax['*'] ?? false) === true;

        if ($thisWildcard && $otherWildcard) {
            $syntax = ['*' => true];
            $builtin = array_flip(self::builtinSyntaxes());
            $names = array_unique(array_merge(
                array_keys($this->allowedSyntax),
                array_keys($other->allowedSyntax),
            ));

            foreach ($names as $name) {
                if ($name === '*') {
                    continue;
                }

                // A built-in syntax is enabled by the wildcard itself, so an
                // explicit `true` on one side must not be read as "the other
                // side does not allow it". A custom syntax passes only when
                // both policies explicitly allow it.
                $syntax[$name] = isset($builtin[$name])
                    ? $this->syntaxEnabled($name) && $other->syntaxEnabled($name)
                    : $this->explicitlyEnabled($name) && $other->explicitlyEnabled($name);
            }

            return $syntax;
        }

        $names = array_merge(
            self::builtinSyntaxes(),
            array_keys($this->allowedSyntax),
            array_keys($other->allowedSyntax),
        );

        $syntax = [];

        foreach (array_unique($names) as $name) {
            if ($name === '*') {
                continue;
            }

            if ($this->syntaxEnabled($name) && $other->syntaxEnabled($name)) {
                $syntax[$name] = true;
            }
        }

        return $syntax;
    }

    /**
     * @param bool|array<string, bool|list<string>> $a
     * @param bool|array<string, bool|list<string>> $b
     * @return bool|array<string, bool|list<string>>
     */
    private static function intersectTags(bool|array $a, bool|array $b): bool|array
    {
        if ($a === false || $a === [] || $b === false || $b === []) {
            return false;
        }

        if ($a === true) {
            return $b;
        }

        if ($b === true) {
            return $a;
        }

        $tags = [];

        foreach ($a as $tag => $attributes) {
            if (!array_key_exists($tag, $b)) {
                continue;
            }

            $otherAttributes = $b[$tag];

            // false for a tag means forbidden; the intersection omits the tag
            // entirely so Texy does not read it as a "tag without attributes".
            if ($attributes === false || $otherAttributes === false) {
                continue;
            }

            if ($attributes === true && $otherAttributes === true) {
                $tags[$tag] = true;
                continue;
            }

            if ($attributes === true) {
                $tags[$tag] = $otherAttributes;
                continue;
            }

            if ($otherAttributes === true) {
                $tags[$tag] = $attributes;
                continue;
            }

            $common = array_values(array_intersect($attributes, $otherAttributes));

            if ($tag === '*' && $common === []) {
                continue;
            }

            $tags[$tag] = $common;
        }

        return $tags;
    }

    /**
     * @param bool|list<string> $a
     * @param bool|list<string> $b
     * @return bool|list<string>
     */
    private static function intersectList(bool|array $a, bool|array $b): bool|array
    {
        if ($a === false || $a === [] || $b === false || $b === []) {
            return false;
        }

        if ($a === true) {
            return $b;
        }

        if ($b === true) {
            return $a;
        }

        $common = array_values(array_intersect($a, $b));

        return $common === [] ? false : $common;
    }

    /**
     * Parses a URL scheme pattern into the set of schemes it allows.
     *
     * Only the strict shape the profiles and filters use is accepted:
     * `~scheme:|scheme?:~A`, where `scheme?:` means the last letter is
     * optional (`https?:` allows both `http` and `https`). Anything else
     * — character classes, groups, escapes, other delimiters or
     * modifiers, uppercase — returns null: such a pattern cannot be
     * proven to allow only the listed schemes.
     *
     * @return array<string, true>|null
     */
    private static function parseSchemes(string $pattern): ?array
    {
        if (preg_match('/\A~(.+)~A\z/s', $pattern, $matches) !== 1) {
            return null;
        }

        $schemes = [];

        foreach (explode('|', $matches[1]) as $alternative) {
            if (preg_match('/\A([a-z][a-z0-9+.\-]*)(\?)?\:\z/', $alternative, $parts) !== 1) {
                return null;
            }

            $schemes[$parts[1]] = true;

            if (($parts[2] ?? '') === '?') {
                if (strlen($parts[1]) < 2) {
                    // A single optional letter would also allow a bare ':'.
                    return null;
                }

                // The optional last letter: https? also allows http.
                $schemes[substr($parts[1], 0, -1)] = true;
            }
        }

        return $schemes;
    }

    /**
     * Builds the canonical scheme pattern for a scheme set.
     *
     * Deterministic regardless of input order, and the built-in profile
     * patterns round-trip unchanged (`https?:` first, then `mailto`,
     * `ftp`, the rest alphabetically), so fingerprints stay stable.
     *
     * @param array<string, true> $schemes
     */
    private static function buildSchemes(array $schemes): string
    {
        if ($schemes === []) {
            return self::NO_SCHEMES;
        }

        $alternatives = [];

        if (isset($schemes['http'], $schemes['https'])) {
            $alternatives[] = 'https?:';
            unset($schemes['http'], $schemes['https']);
        }

        $rank = ['http' => 0, 'https' => 1, 'mailto' => 2, 'ftp' => 3];
        $rest = array_keys($schemes);
        usort(
            $rest,
            static fn (string $a, string $b): int => [$rank[$a] ?? 4, $a] <=> [$rank[$b] ?? 4, $b],
        );

        foreach ($rest as $scheme) {
            $alternatives[] = $scheme . ':';
        }

        return '~' . implode('|', $alternatives) . '~A';
    }

    /**
     * Intersection of two scheme patterns. An unparseable pattern on
     * either side fails closed to no schemes: what it allows cannot be
     * proven, so nothing may pass on its account.
     */
    private static function intersectSchemes(string $a, string $b): string
    {
        $schemesA = self::parseSchemes($a);
        $schemesB = self::parseSchemes($b);

        if ($schemesA === null || $schemesB === null) {
            return self::NO_SCHEMES;
        }

        return self::buildSchemes(array_intersect_key($schemesA, $schemesB));
    }

    /**
     * Is every scheme the candidate allows also allowed by the base?
     *
     * Identical patterns are trivially a subset (reflexivity); otherwise
     * both must parse into scheme sets and the candidate set must fit
     * into the base set. A foreign pattern is never a subset of a
     * different one, so a filter cannot smuggle schemes past validation
     * with a pattern this comparison does not understand.
     */
    private static function schemesAreSubsetOf(string $candidate, string $base): bool
    {
        if ($candidate === $base) {
            return true;
        }

        $candidateSchemes = self::parseSchemes($candidate);
        $baseSchemes = self::parseSchemes($base);

        if ($candidateSchemes === null || $baseSchemes === null) {
            return false;
        }

        return array_diff_key($candidateSchemes, $baseSchemes) === [];
    }

    /**
     * Intersection id: when the result matches one of the input policies,
     * it carries that policy's id. Otherwise the order of known profiles
     * decides, or failing that, the first policy.
     *
     * @param array<string, bool>                   $syntax
     * @param bool|array<string, bool|list<string>> $tags
     * @param bool|list<string>                     $classes
     * @param bool|list<string>                     $styles
     */
    private function intersectId(
        self $other,
        array $syntax,
        bool|array $tags,
        bool|array $classes,
        bool|array $styles,
    ): string {
        if ($this->dataEquals($syntax, $tags, $classes, $styles)) {
            return $this->id;
        }

        if ($other->dataEquals($syntax, $tags, $classes, $styles)) {
            return $other->id;
        }

        $rank = ['guest' => 0, 'author' => 1, 'trusted' => 2];

        if (isset($rank[$this->id], $rank[$other->id])) {
            return $rank[$this->id] <= $rank[$other->id] ? $this->id : $other->id;
        }

        return $this->id;
    }

    /**
     * @param array<string, bool>                   $syntax
     * @param bool|array<string, bool|list<string>> $tags
     * @param bool|list<string>                     $classes
     * @param bool|list<string>                     $styles
     */
    private function dataEquals(
        array $syntax,
        bool|array $tags,
        bool|array $classes,
        bool|array $styles,
    ): bool {
        $candidate = new self($this->id, $syntax, $tags, $classes, $styles);

        return $candidate->isSubsetOf($this->withLinkPolicyOf($candidate), self::builtinSyntaxes())
            && $this->isSubsetOf($candidate->withLinkPolicyOf($this), self::builtinSyntaxes());
    }

    private function tagsAreSubsetOf(self $other): bool
    {
        if ($this->allowedTags === false) {
            return true;
        }

        if ($other->allowedTags === true) {
            return true;
        }

        if ($this->allowedTags === true || !is_array($other->allowedTags)) {
            return false;
        }

        foreach ($this->allowedTags as $tag => $attributes) {
            if ($attributes === false) {
                continue;
            }

            if (!array_key_exists($tag, $other->allowedTags)) {
                return false;
            }

            $otherAttributes = $other->allowedTags[$tag];

            if ($attributes === true) {
                if ($otherAttributes !== true) {
                    return false;
                }

                continue;
            }

            if ($otherAttributes === true) {
                continue;
            }

            if (!is_array($attributes) || !is_array($otherAttributes)) {
                return false;
            }

            foreach ($attributes as $attribute) {
                if (!is_string($attribute) || !in_array($attribute, $otherAttributes, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param bool|list<string> $candidate
     * @param bool|list<string> $base
     */
    private function listIsSubsetOf(bool|array $candidate, bool|array $base): bool
    {
        if ($candidate === false || $candidate === []) {
            return true;
        }

        if ($base === true) {
            return true;
        }

        if ($candidate === true || !is_array($base)) {
            return false;
        }

        foreach ($candidate as $value) {
            if (!is_string($value) || !in_array($value, $base, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Stable policy fingerprint for the cache key. Independent of key order.
     */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode(
            self::normalized($this->toArray()),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'version' => $this->version,
            'allowedSyntax' => $this->allowedSyntax,
            'allowedTags' => $this->allowedTags,
            'allowedClasses' => $this->allowedClasses,
            'allowedStyles' => $this->allowedStyles,
            'linkSchemes' => $this->linkSchemes,
            'imageSchemes' => $this->imageSchemes,
            'linkNoFollow' => $this->linkNoFollow,
        ];
    }

    /**
     * Builds a policy from a stored snapshot.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;

        if (!is_string($id) || $id === '') {
            throw new InvalidArgumentException('Policy has no valid id.');
        }

        $syntax = $data['allowedSyntax'] ?? null;

        if (!is_array($syntax)) {
            throw new InvalidArgumentException('Policy has no valid syntax map.');
        }

        $allowedSyntax = [];

        foreach ($syntax as $name => $enabled) {
            if (!is_string($name) || !is_bool($enabled)) {
                throw new InvalidArgumentException('The syntax map must be syntax => bool.');
            }

            $allowedSyntax[$name] = $enabled;
        }

        $allowedTags = $data['allowedTags'] ?? null;

        if (!is_bool($allowedTags) && !is_array($allowedTags)) {
            throw new InvalidArgumentException('Policy has no valid allowedTags.');
        }

        if (is_array($allowedTags)) {
            foreach ($allowedTags as $tag => $attributes) {
                if (!is_string($tag) || $tag === '') {
                    throw new InvalidArgumentException('Policy allowedTags must be tag => attributes.');
                }

                if (is_bool($attributes)) {
                    continue;
                }

                if (!is_array($attributes) || !array_is_list($attributes)) {
                    throw new InvalidArgumentException('Policy allowedTags attributes must be bool or a list.');
                }

                foreach ($attributes as $attribute) {
                    if (!is_string($attribute)) {
                        throw new InvalidArgumentException('Policy allowedTags attributes must be strings.');
                    }
                }
            }
        }

        return new self(
            $id,
            $allowedSyntax,
            $allowedTags,
            self::tagsValue($data['allowedClasses'] ?? false),
            self::tagsValue($data['allowedStyles'] ?? false),
            is_string($data['linkSchemes'] ?? null) ? $data['linkSchemes'] : self::LINK_SCHEMES,
            is_string($data['imageSchemes'] ?? null) ? $data['imageSchemes'] : self::IMAGE_SCHEMES,
            is_int($data['version'] ?? null) ? $data['version'] : self::VERSION,
            // Fail closed: nofollow is disabled only by an explicit false.
            ($data['linkNoFollow'] ?? true) !== false,
        );
    }

    /**
     * @return bool|list<string>
     * @throws InvalidArgumentException
     */
    private static function tagsValue(mixed $value): bool|array
    {
        if (is_bool($value)) {
            return $value;
        }

        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Policy class/style list must be bool or a list.');
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new InvalidArgumentException('Policy class/style list must contain strings.');
            }
        }

        return $value;
    }

    private static function normalized(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);

        foreach ($value as $key => $item) {
            $value[$key] = self::normalized($item);
        }

        if (!$isList) {
            ksort($value);
        }

        return $value;
    }
}
