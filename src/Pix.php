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
 * Valida chaves PIX (DICT do Banco Central), um composto dos cinco tipos de chave: CPF,
 * CNPJ, e-mail, telefone (E.164) e a chave aleatória (EVP, um UUID).
 *
 * A validação é só de formato e dígito verificador (as chaves CPF e CNPJ passam pelos
 * próprios validadores); não confere se a chave está registrada no DICT, que é uma
 * consulta online. O tipo detectado fica em {@see DocumentMeta::$keyType}.
 *
 * Use como objeto (`(new Pix($value))->validate()`, com listas de permissão e de bloqueio)
 * ou pelos atalhos estáticos, que espelham os auxiliares do TypeScript:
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
    /** Chave aleatória (EVP): um UUID em grupos hexadecimais 8-4-4-4-12, de qualquer versão e caixa. */
    private const EVP = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** Chave de telefone em E.164: '+', um primeiro dígito diferente de zero, de 3 a 15 dígitos no total. */
    private const PHONE = '/^\+[1-9][0-9]\d{1,13}$/';

    /**
     * Formato pragmático de e-mail: algo, '@', algo, '.', algo, sem '@' nem espaço em branco
     * ASCII nas partes (o mesmo conjunto que o TypeScript usa, escrito por extenso porque o
     * \s do PCRE depende da localidade quando o modificador u não está presente).
     */
    private const EMAIL = '/^[^@\t\n\x0B\f\r ]+@[^@\t\n\x0B\f\r ]+\.[^@\t\n\x0B\f\r ]+$/';

    /** O DICT limita a chave de e-mail a 77 caracteres. */
    private const EMAIL_MAX_LENGTH = 77;

    /** Os 67 códigos de área (DDD) que a Anatel atribui no Brasil, usados pelo gerador de telefone. */
    private const DDDS = [
        '11', '12', '13', '14', '15', '16', '17', '18', '19', '21', '22', '24', '27', '28', '31',
        '32', '33', '34', '35', '37', '38', '41', '42', '43', '44', '45', '46', '47', '48', '49',
        '51', '53', '54', '55', '61', '62', '63', '64', '65', '66', '67', '68', '69', '71', '73',
        '74', '75', '77', '79', '81', '82', '83', '84', '85', '86', '87', '88', '89', '91', '92',
        '93', '94', '95', '96', '97', '98', '99',
    ];

    /** Valida $value e devolve o resultado completo; meta->keyType traz o tipo da chave. */
    public static function validateValue(string $value): ValidationResult
    {
        return (new self($value))->validate();
    }

    /** True quando $value é uma chave PIX válida de qualquer um dos cinco tipos. */
    public static function isValidValue(string $value): bool
    {
        return (new self($value))->isValid();
    }

    /** Chaves PIX não têm máscara: devolve a chave sem os espaços em branco das pontas. */
    public static function formatValue(string $value): string
    {
        return (new self($value))->format();
    }

    /** Remove os espaços em branco das pontas; a chave em si fica como foi digitada. */
    public static function stripValue(string $value): string
    {
        return (new self($value))->strip();
    }

    /**
     * Gera uma chave PIX válida do tipo informado (chave aleatória por padrão).
     *
     * As chaves CPF e CNPJ vêm sem máscara; o e-mail usa o domínio reservado `example.com`;
     * o telefone é um celular brasileiro em E.164 (`+55`, um DDD real e 9 dígitos começando
     * com 9). Só para dados de teste: nenhuma delas está registrada no DICT.
     *
     * @param string $type Um de 'cpf', 'cnpj', 'email', 'phone' ou 'evp'.
     *
     * @throws \InvalidArgumentException Quando $type não é um dos cinco tipos de chave.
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
     * Chaves PIX não são só dígitos: o valor fica como foi digitado, sem os espaços em branco
     * das pontas que trim() remove (espaço, tabulação, quebra de linha, retorno de carro, NUL
     * e tabulação vertical). O lado TypeScript remove os mesmos caracteres.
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

    /** O tipo de chave detectado. */
    protected function extractMeta(string $normalized): DocumentMeta
    {
        return new DocumentMeta(keyType: self::detectType($normalized));
    }

    /** Um UUID versão 4 aleatório, em minúsculas. */
    private static function randomUuid(): string
    {
        $variant = '89ab'[Random::randomInt(0, 3)];

        return self::randomHex(8) . '-' . self::randomHex(4) . '-4' . self::randomHex(3) . '-'
            . $variant . self::randomHex(3) . '-' . self::randomHex(12);
    }

    /** $count dígitos hexadecimais aleatórios, em minúsculas. */
    private static function randomHex(int $count): string
    {
        $out = '';
        for ($i = 0; $i < $count; $i++) {
            $out .= dechex(Random::randomInt(0, 15));
        }

        return $out;
    }

    /**
     * Classifica a chave pelo formato. A ordem importa: '+' e '@' não deixam dúvida; o UUID
     * é verificado antes dos tamanhos só de dígitos do CPF (11) e do CNPJ (14).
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
