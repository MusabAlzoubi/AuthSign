<?php

declare(strict_types=1);

namespace AuthSign\Jwt\Algorithm;

use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Jwt\Exception\SignatureException;

/**
 * ECDSA using P-256 and SHA-256 (JWA "ES256"), built on ext-openssl only.
 *
 * JOSE requires the signature to be the fixed 64-byte concatenation R||S, while openssl
 * produces and consumes the ASN.1/DER ECDSA-Sig-Value. This class converts between the two.
 *
 * Signatures are canonical (AS-07): sign() always emits low-S (s <= n/2), and
 * verify() rejects r or s outside [1, n-1] and any high-S signature, so a valid
 * token has exactly one signature encoding (no (r, n-s) twin).
 */
final class Es256
{
    public const ALG = 'ES256';
    private const COORD_BYTES = 32; // P-256: R and S are 32 bytes each
    /** P-256 group order n, and floor(n/2), big-endian hex. */
    private const ORDER_HEX = 'ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551';
    private const HALF_ORDER_HEX = '7fffffff800000007fffffffffffffffde737d56d38bcf4279dce5617e3192a8';

    /**
     * @param resource|\OpenSSLAsymmetricKey $privateKey
     * @throws JwtException on an openssl failure.
     */
    public static function sign(string $message, $privateKey): string
    {
        $der = '';
        if (openssl_sign($message, $der, $privateKey, OPENSSL_ALGO_SHA256) !== true) {
            throw new JwtException('ES256 signing failed: ' . self::opensslErrors());
        }

        $raw = self::derToRaw($der);
        $s = substr($raw, self::COORD_BYTES);
        if (strcmp($s, hex2bin(self::HALF_ORDER_HEX)) > 0) {
            $raw = substr($raw, 0, self::COORD_BYTES) . self::subtract(hex2bin(self::ORDER_HEX), $s);
        }

        return $raw;
    }

    /**
     * @param resource|\OpenSSLAsymmetricKey $publicKey
     * @throws SignatureException when the signature is the wrong shape.
     */
    public static function verify(string $message, string $rawSignature, $publicKey): bool
    {
        if (strlen($rawSignature) !== self::COORD_BYTES * 2) {
            throw new SignatureException('ES256 signature must be 64 bytes.');
        }
        // Fixed-width big-endian strings of equal length compare like the integers.
        $r = substr($rawSignature, 0, self::COORD_BYTES);
        $s = substr($rawSignature, self::COORD_BYTES);
        $zero = str_repeat("\x00", self::COORD_BYTES);
        $order = hex2bin(self::ORDER_HEX);
        if ($r === $zero || $s === $zero || strcmp($r, $order) >= 0 || strcmp($s, $order) >= 0) {
            throw new SignatureException('ES256 signature value out of range.');
        }
        if (strcmp($s, hex2bin(self::HALF_ORDER_HEX)) > 0) {
            throw new SignatureException('ES256 signature is not canonical (high S).');
        }

        $result = openssl_verify($message, self::rawToDer($rawSignature), $publicKey, OPENSSL_ALGO_SHA256);
        if ($result === -1) {
            throw new SignatureException('ES256 verification error: ' . self::opensslErrors());
        }

        return $result === 1;
    }

    /** $a - $b for equal-length big-endian unsigned integers with $a >= $b. */
    private static function subtract(string $a, string $b): string
    {
        $out = '';
        $borrow = 0;
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            $d = ord($a[$i]) - ord($b[$i]) - $borrow;
            $borrow = $d < 0 ? 1 : 0;
            $out = chr($d + ($borrow << 8)) . $out;
        }

        return $out;
    }

    /** DER ECDSA-Sig-Value -> fixed 64-byte R||S. */
    private static function derToRaw(string $der): string
    {
        $offset = 0;
        self::expectByte($der, $offset, 0x30, 'sequence');
        self::readLength($der, $offset); // total length; not needed beyond advancing
        $r = self::readInteger($der, $offset);
        $s = self::readInteger($der, $offset);

        return self::toFixed($r) . self::toFixed($s);
    }

    /** Fixed 64-byte R||S -> DER ECDSA-Sig-Value. */
    private static function rawToDer(string $raw): string
    {
        $r = self::derInteger(substr($raw, 0, self::COORD_BYTES));
        $s = self::derInteger(substr($raw, self::COORD_BYTES));
        $body = $r . $s;

        return "\x30" . self::derLength(strlen($body)) . $body;
    }

    private static function readInteger(string $der, int &$offset): string
    {
        self::expectByte($der, $offset, 0x02, 'integer');
        $length = self::readLength($der, $offset);
        if ($length <= 0 || $offset + $length > strlen($der)) {
            throw new JwtException('Malformed DER integer.');
        }
        $value = substr($der, $offset, $length);
        $offset += $length;

        return $value;
    }

    /** Strip the DER sign byte / leading zeros and left-pad to 32 bytes. */
    private static function toFixed(string $integer): string
    {
        $integer = ltrim($integer, "\x00");
        if (strlen($integer) > self::COORD_BYTES) {
            throw new JwtException('DER integer larger than the P-256 field.');
        }

        return str_pad($integer, self::COORD_BYTES, "\x00", STR_PAD_LEFT);
    }

    /** Encode 32 raw bytes as a minimal, non-negative DER INTEGER. */
    private static function derInteger(string $coordinate): string
    {
        $value = ltrim($coordinate, "\x00");
        if ($value === '') {
            $value = "\x00";
        }
        // Prepend 0x00 when the high bit is set, so the integer stays positive.
        if ((ord($value[0]) & 0x80) !== 0) {
            $value = "\x00" . $value;
        }

        return "\x02" . self::derLength(strlen($value)) . $value;
    }

    private static function expectByte(string $der, int &$offset, int $expected, string $what): void
    {
        if (!isset($der[$offset]) || ord($der[$offset]) !== $expected) {
            throw new JwtException("Malformed DER signature: expected {$what}.");
        }
        $offset++;
    }

    private static function readLength(string $der, int &$offset): int
    {
        if (!isset($der[$offset])) {
            throw new JwtException('Truncated DER length.');
        }
        $first = ord($der[$offset++]);
        if ($first < 0x80) {
            return $first;
        }
        $byteCount = $first & 0x7f;
        if ($byteCount === 0 || $byteCount > 2 || $offset + $byteCount > strlen($der)) {
            throw new JwtException('Unsupported DER length.');
        }
        $length = 0;
        for ($i = 0; $i < $byteCount; $i++) {
            $length = ($length << 8) | ord($der[$offset++]);
        }

        return $length;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        if ($length < 0x100) {
            return "\x81" . chr($length);
        }

        return "\x82" . chr(($length >> 8) & 0xff) . chr($length & 0xff);
    }

    private static function opensslErrors(): string
    {
        $messages = [];
        while (($error = openssl_error_string()) !== false) {
            $messages[] = $error;
        }

        return $messages === [] ? 'unknown error' : implode('; ', $messages);
    }
}
