<?php

declare(strict_types=1);

namespace AuthSign\Scope;

/**
 * A set of space-delimited scope strings (RFC 6749 §3.3), such as
 * "hakeemi:read certificate:write".
 *
 * Two kinds of scope token:
 *   - module scope   "module:read" / "module:write" ({@see MODULE_PATTERN}); a grant of
 *     "module:write" also satisfies a required "module:read" (write implies read);
 *   - endpoint scope "module/controller/action" ({@see ENDPOINT_PATTERN}): the guard's
 *     route key itself (Yii's $action->getUniqueId(), lowercased). It grants exactly
 *     that one action, for any HTTP method that reaches it, and nothing else: not the
 *     module, not a prefix, no wildcard.
 *
 * Matching is deny-by-default: an empty granted set grants nothing.
 */
final class Scope
{
    public const MODULE_PATTERN = '/^[a-z0-9][a-z0-9_-]*:(read|write)$/';
    public const ENDPOINT_PATTERN = '#^[a-z0-9_-]+(?:/[a-z0-9_-]+)+$#';
    /** Longest endpoint scope (same as the longest override route). */
    public const MAX_ENDPOINT_LENGTH = 190;

    /** @var string[] */
    private array $scopes;

    /** @param string[] $scopes */
    private function __construct(array $scopes)
    {
        // Normalise: unique, non-empty, preserve order of first appearance.
        $this->scopes = array_values(array_unique(array_filter($scopes, static function ($s): bool {
            return $s !== '';
        })));
    }

    public static function fromString(string $scope): self
    {
        return new self(preg_split('/\s+/', trim($scope)) ?: []);
    }

    /** @param string[] $scopes */
    public static function fromArray(array $scopes): self
    {
        return new self($scopes);
    }

    /**
     * Does this set satisfy the required scope?
     */
    public function grants(string $required): bool
    {
        $required = trim($required);
        if ($required === '') {
            // No scope required by the route; allow.
            return true;
        }
        if (in_array($required, $this->scopes, true)) {
            return true;
        }

        // "module:write" implies "module:read".
        if (substr($required, -5) === ':read') {
            $module = substr($required, 0, -5);
            return in_array($module . ':write', $this->scopes, true);
        }

        return false;
    }

    /**
     * Does this set allow the request? Either it grants the scope the route requires
     * ({@see grants()}, overrides and write-implies-read included), or it holds the
     * endpoint scope equal to the route key (exact match; the route is compared
     * lowercased and without surrounding slashes, the scope as issued).
     */
    public function grantsRoute(string $required, string $route): bool
    {
        if ($this->grants($required)) {
            return true;
        }
        $endpoint = self::endpointFor($route);

        return $endpoint !== null && in_array($endpoint, $this->scopes, true);
    }

    /** The endpoint scope for a guard route, or null when the route cannot be one. */
    public static function endpointFor(string $route): ?string
    {
        $route = strtolower(trim($route, '/'));

        return self::isEndpoint($route) ? $route : null;
    }

    public static function isModule(string $scope): bool
    {
        return preg_match(self::MODULE_PATTERN, $scope) === 1;
    }

    public static function isEndpoint(string $scope): bool
    {
        return strlen($scope) <= self::MAX_ENDPOINT_LENGTH && preg_match(self::ENDPOINT_PATTERN, $scope) === 1;
    }

    /** A valid scope token of either kind (exact, lowercase form). */
    public static function isValid(string $scope): bool
    {
        return self::isModule($scope) || self::isEndpoint($scope);
    }

    /** @return string[] the endpoint scopes in this set */
    public function endpoints(): array
    {
        return array_values(array_filter($this->scopes, static function (string $s): bool {
            return strpos($s, '/') !== false;
        }));
    }

    public function isEmpty(): bool
    {
        return $this->scopes === [];
    }

    /** @return string[] */
    public function toArray(): array
    {
        return $this->scopes;
    }

    public function __toString(): string
    {
        return implode(' ', $this->scopes);
    }

    /** Return the subset of this set that is also in $allowed (for scope clamping at issue time). */
    public function intersect(Scope $allowed): self
    {
        return new self(array_values(array_intersect($this->scopes, $allowed->scopes)));
    }
}
