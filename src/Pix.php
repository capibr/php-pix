<?php

declare(strict_types=1);

namespace Capibr\Pix;

use Capibr\Cnpj\Cnpj;
use Capibr\Core\Contracts\AbstractValidatableDocument;
use Capibr\Core\Contracts\DocumentMeta;
use Capibr\Core\Contracts\ReasonCode;
use Capibr\Core\Contracts\ValidationResult;
use Capibr\Core\Support\Random;
use Capibr\Cpf\Cpf;

/**
 * Validates PIX keys (Banco Central DICT), a composite of the five key types: CPF, CNPJ,
 * e-mail, phone (E.164) and the random key (EVP, a UUID).
 *
 * Validation is format and checksum only (CPF and CNPJ keys go through their own
 * validators); it does not check whether the key is registered in the DICT, which is an
 * online lookup. The detected type is exposed as {@see DocumentMeta::$keyType}.
 *
 * Use it as an object (`(new Pix($value))->validate()`, with allow and deny lists)
 * or through the static shortcuts, which mirror the TypeScript helpers:
 *
 * | PHP                      | TypeScript       |
 * | ------------------------ | ---------------- |
 * | `Pix::validateValue($v)` | `validate(v)`    |
 * | `Pix::isValidValue($v)`  | `isValid(v)`     |
 * | `Pix::formatValue($v)`   | `format(v)`      |
 * | `Pix::stripValue($v)`    | `strip(v)`       |
 * | `Pix::generate($type)`   | `generate(type)` |
 *
 * @api
 */
final class Pix extends AbstractValidatableDocument
{
    /** Random key (EVP): a UUID in 8-4-4-4-12 hexadecimal groups, any version, any case. */
    private const EVP = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** Phone key in E.164: '+', a non-zero leading digit, 3 to 15 digits in all. */
    private const PHONE = '/^\+[1-9][0-9]\d{1,13}$/';

    /**
     * Pragmatic e-mail shape: something, '@', something, '.', something, with no '@' or ASCII
     * whitespace in the parts (without the u modifier, \s is ASCII whitespace only).
     */
    private const EMAIL = '/^[^@\s]+@[^@\s]+\.[^@\s]+$/';

    /** The DICT caps an e-mail key at 77 characters. */
    private const EMAIL_MAX_LENGTH = 77;

    /** The 67 area codes (DDD) Anatel assigns in Brazil, used by the phone generator. */
    private const DDDS = [
        '11', '12', '13', '14', '15', '16', '17', '18', '19', '21', '22', '24', '27', '28', '31',
        '32', '33', '34', '35', '37', '38', '41', '42', '43', '44', '45', '46', '47', '48', '49',
        '51', '53', '54', '55', '61', '62', '63', '64', '65', '66', '67', '68', '69', '71', '73',
        '74', '75', '77', '79', '81', '82', '83', '84', '85', '86', '87', '88', '89', '91', '92',
        '93', '94', '95', '96', '97', '98', '99',
    ];

    /** Validates $value and returns the rich result; meta->keyType holds the key type. */
    public static function validateValue(string $value): ValidationResult
    {
        return (new self($value))->validate();
    }

    /** True when $value is a valid PIX key of any of the five types. */
    public static function isValidValue(string $value): bool
    {
        return (new self($value))->isValid();
    }

    /** PIX keys have no mask: returns the key without the surrounding whitespace. */
    public static function formatValue(string $value): string
    {
        return (new self($value))->format();
    }

    /** Removes the surrounding whitespace; the key itself is kept as typed. */
    public static function stripValue(string $value): string
    {
        return (new self($value))->strip();
    }

    /**
     * Generates a valid PIX key of the given type (a random key by default).
     *
     * CPF and CNPJ keys are unmasked; the e-mail uses the reserved `example.com` domain;
     * the phone is a Brazilian mobile in E.164 (`+55`, a real area code and 9 digits
     * starting with 9). For test data only: none of them is registered in the DICT.
     *
     * @param string $type One of 'cpf', 'cnpj', 'email', 'phone' or 'evp'.
     *
     * @throws \InvalidArgumentException When $type is not one of the five key types.
     */
    public static function generate(string $type = 'evp'): string
    {
        return match ($type) {
            'cpf' => Cpf::generate(),
            'cnpj' => Cnpj::generate(),
            'email' => 'pix' . Random::randomDigits(8) . '@example.com',
            'phone' => '+55' . self::DDDS[Random::randomInt(0, count(self::DDDS) - 1)] . '9' . Random::randomDigits(8),
            'evp' => self::randomUuid(),
            default => throw new \InvalidArgumentException("Unknown PIX key type: {$type}"),
        };
    }

    protected function documentName(): string
    {
        return 'pix';
    }

    /**
     * PIX keys are not digit-only: the value is kept as typed, without the surrounding
     * whitespace that trim() removes (space, tab, line feed, carriage return, NUL and
     * vertical tab). The TypeScript side trims the same characters.
     */
    protected function sanitize(string $value): string
    {
        return trim($value);
    }

    protected function doValidate(): ?ReasonCode
    {
        $value = $this->sanitize($this->raw());

        return match (self::detectType($value)) {
            'cpf' => Cpf::isValidValue($value) ? null : ReasonCode::BadCheckDigit,
            'cnpj' => Cnpj::isValidValue($value) ? null : ReasonCode::BadCheckDigit,
            null => ReasonCode::InvalidFormat,
            default => null,
        };
    }

    /** The detected key type. */
    protected function extractMeta(string $normalized): DocumentMeta
    {
        return new DocumentMeta(keyType: self::detectType($normalized));
    }

    /** A random version-4 UUID in lower case. */
    private static function randomUuid(): string
    {
        $variant = '89ab'[Random::randomInt(0, 3)];

        return self::randomHex(8) . '-' . self::randomHex(4) . '-4' . self::randomHex(3) . '-'
            . $variant . self::randomHex(3) . '-' . self::randomHex(12);
    }

    /** $count random lower-case hexadecimal digits. */
    private static function randomHex(int $count): string
    {
        $out = '';
        for ($i = 0; $i < $count; $i++) {
            $out .= dechex(Random::randomInt(0, 15));
        }

        return $out;
    }

    /**
     * Classifies the key by its shape. Order matters: '+' and '@' are unambiguous; a UUID
     * is checked before the digit-only lengths of CPF (11) and CNPJ (14).
     *
     * @return 'cpf'|'cnpj'|'email'|'phone'|'evp'|null
     */
    private static function detectType(string $value): ?string
    {
        if (str_starts_with($value, '+')) {
            return preg_match(self::PHONE, $value) === 1 ? 'phone' : null;
        }
        if (str_contains($value, '@')) {
            return strlen($value) <= self::EMAIL_MAX_LENGTH && preg_match(self::EMAIL, $value) === 1 ? 'email' : null;
        }
        if (preg_match(self::EVP, $value) === 1) {
            return 'evp';
        }
        if (preg_match('/^\d{11}$/', $value) === 1) {
            return 'cpf';
        }
        if (preg_match('/^\d{14}$/', $value) === 1) {
            return 'cnpj';
        }

        return null;
    }
}
