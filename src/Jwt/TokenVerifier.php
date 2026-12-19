<?php

declare(strict_types=1);

namespace AuthSign\Jwt;

use AuthSign\Jwt\Algorithm\Es256;
use AuthSign\Jwt\Exception\ExpiredTokenException;
use AuthSign\Jwt\Exception\InvalidTokenException;
use AuthSign\Jwt\Exception\SignatureException;
use AuthSign\Jwt\Exception\UnknownKeyException;
use AuthSign\Support\Base64Url;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * Verifies an ES256 access token, failing closed on anything unexpected.
 *
 * The algorithm is pinned to ES256 and is NEVER read from the token header, so a
 * forged `alg: none` or `alg: HS256` token is rejected outright. Claims are only
 * trusted after the signature has verified.
 */
final class TokenVerifier
{
    private Jwks $jwks;
    private string $expectedIssuer;
    private string $expectedAudience;
    private int $leeway;
    private Clock $clock;

    public function __construct(
        Jwks $jwks,
        string $expectedIssuer,
        string $expectedAudience,
        int $leeway = 30,
        ?Clock $clock = null
    ) {
        $this->jwks = $jwks;
        $this->expectedIssuer = $expectedIssuer;
        $this->expectedAudience = $expectedAudience;
        $this->leeway = max(0, $leeway);
        $this->clock = $clock ?? new SystemClock();
    }

    /** Return a copy that trusts a different key set (used after a JWKS refetch). */
    public function withJwks(Jwks $jwks): self
    {
        return new self($jwks, $this->expectedIssuer, $this->expectedAudience, $this->leeway, $this->clock);
    }

    /**
     * @throws UnknownKeyException   the kid is not in the trusted set (caller may refetch).
     * @throws SignatureException    the signature did not verify.
     * @throws ExpiredTokenException the token is past exp.
     * @throws InvalidTokenException the token is malformed or a claim is unacceptable.
     */
    public function verify(string $jwt): Claims
    {
        try {
            return $this->verifyToken($jwt);
        } catch (InvalidTokenException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Anything else raised while parsing attacker-supplied input (bad base64url,
            // a DER/openssl error, a type error on odd claim values) is a bad token,
            // never an outage: 401, not 503/500 (AS-10).
            throw new InvalidTokenException('Token is malformed.', 0, $e);
        }
    }

    private function verifyToken(string $jwt): Claims
    {
        [$encodedHeader, $encodedPayload, $encodedSignature] = $this->split($jwt);

        $header = $this->decodeJson(Base64Url::decode($encodedHeader), 'header');
        $this->assertHeader($header);

        $key = $this->jwks->get((string) $header['kid']);
        if ($key === null) {
            throw new UnknownKeyException('Unrecognised signing key: ' . (string) $header['kid']);
        }

        // Verify the signature over the exact signing input BEFORE trusting any claim.
        $signature = Base64Url::decode($encodedSignature);
        if (!Es256::verify($encodedHeader . '.' . $encodedPayload, $signature, $key->publicKey())) {
            throw new SignatureException('Token signature is invalid.');
        }

        $claims = new Claims($this->decodeJson(Base64Url::decode($encodedPayload), 'payload'));
        $this->assertClaims($claims);

        return $claims;
    }

    /** @return array{0:string,1:string,2:string} */
    private function split(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new InvalidTokenException('Token is not a well-formed JWS.');
        }

        return [$parts[0], $parts[1], $parts[2]];
    }

    /** @param array<string,mixed> $header */
    private function assertHeader(array $header): void
    {
        if (($header['alg'] ?? null) !== Es256::ALG) {
            throw new InvalidTokenException('Unexpected token algorithm; only ES256 is accepted.');
        }

        $typ = strtolower((string) ($header['typ'] ?? ''));
        if ($typ !== 'at+jwt' && $typ !== 'application/at+jwt') {
            throw new InvalidTokenException('Unexpected token type; expected at+jwt.');
        }

        if (!isset($header['kid']) || !is_string($header['kid']) || $header['kid'] === '') {
            throw new InvalidTokenException('Token header is missing a key id (kid).');
        }
    }

    private function assertClaims(Claims $claims): void
    {
        if ($claims->issuer() !== $this->expectedIssuer) {
            throw new InvalidTokenException('Token issuer is not trusted.');
        }

        if (!in_array($this->expectedAudience, $claims->audiences(), true)) {
            throw new InvalidTokenException('Token audience does not match this resource server.');
        }

        $now = $this->clock->now();

        $exp = $claims->expiresAt();
        if ($exp === null) {
            throw new InvalidTokenException('Token has no expiry.');
        }
        if ($now > $exp + $this->leeway) {
            throw new ExpiredTokenException('Token has expired.');
        }

        $nbf = $claims->get('nbf');
        if ($nbf !== null && $now < (int) $nbf - $this->leeway) {
            throw new InvalidTokenException('Token is not yet valid.');
        }

        $iat = $claims->issuedAt();
        if ($iat !== null && $iat > $now + $this->leeway) {
            throw new InvalidTokenException('Token was issued in the future.');
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function decodeJson(string $json, string $what): array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new InvalidTokenException("Token {$what} is not a JSON object.");
        }

        return $data;
    }
}
