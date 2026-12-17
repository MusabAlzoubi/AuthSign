<?php

declare(strict_types=1);

namespace AuthSign\Scope;

/**
 * A set of space-delimited scope strings (RFC 6749 §3.3), such as
 * "hakeemi:read certificate:write".
 *
 * Matching is deny-by-default: an empty granted set grants nothing. A grant
 * of "module:write" also satisfies a required "module:read", since write
 * implies read for the same module.
 */
final class Scope
{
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
