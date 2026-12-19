<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

/**
 * Normalises a parsed form body ($_POST) for the token and introspection endpoints
 * (QA-SV-04). PHP turns `client_id[]=a` into an array; the issuer used to cast such
 * a field with (string), which yields the literal "Array" plus a PHP warning (and a
 * 500 under frameworks that turn warnings into exceptions).
 *
 * Here every top-level value becomes a string WITHOUT a warning: strings pass
 * unchanged, other scalars are cast, null becomes '', and an array becomes "Array",
 * the same value the cast produced, so the responses (unsupported_grant_type,
 * invalid_scope, invalid_client, inactive) stay what they always were. "Array" is
 * never a valid grant type, scope, generated secret or token, so a non-string field
 * can never authenticate or widen anything.
 */
final class FormFields
{
    /**
     * @param array<mixed> $post
     * @return array<string,string>
     */
    public static function normalise(array $post): array
    {
        $out = [];
        foreach ($post as $name => $value) {
            $out[(string) $name] = self::value($value);
        }

        return $out;
    }

    /** @param mixed $value */
    public static function value($value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value) || is_object($value)) {
            return 'Array';
        }

        return $value === null ? '' : (string) $value;
    }
}
