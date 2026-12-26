<?php

declare(strict_types=1);

use Capibr\Core\Contracts\DocumentMeta;
use Capibr\Core\Contracts\ReasonCode;
use Capibr\Core\Exceptions\ValidationException;
use Capibr\Pix\Pix;

describe(Pix::class, function () {

    it('accepts each of the five key types and reports keyType', function () {
        // Lista de pares [chave, tipo]: evita que o PHP transforme chaves string numéricas em inteiros.
        $cases = [
            ['52998224725', 'cpf'],
            ['84773274000103', 'cnpj'],
            ['pix@bcb.gov.br', 'email'],
            ['+5510998765432', 'phone'],
            ['550e8400-e29b-41d4-a716-446655440000', 'evp'],
        ];

        foreach ($cases as [$key, $type]) {
            $result = (new Pix($key))->validate();
            expect($result->valid)->toBeTrue()
                ->and($result->meta?->keyType)->toBe($type);
        }
    });

    it('validate() returns the full result with the key type in meta', function () {
        $result = (new Pix('  pix@bcb.gov.br '))->validate();
        expect($result->valid)->toBeTrue()
            ->and($result->reason)->toBeNull()
            ->and($result->normalized)->toBe('pix@bcb.gov.br')
            ->and($result->meta)->toEqual(new DocumentMeta(keyType: 'email'));
    });

    it('accepts a generic UUID as EVP (the DICT does not require version 4)', function () {
        expect((new Pix('123e4567-e89b-12d3-a456-426655440000'))->isValid())->toBeTrue()
            ->and((new Pix('f81d4fae-7dec-11d0-a765-00a0c91e6bf6'))->validate()->meta?->keyType)->toBe('evp');
    });

    it('accepts an EVP in upper or mixed case and keeps the case', function () {
        $result = (new Pix('F81D4FAE-7DEC-11d0-A765-00A0C91E6BF6'))->validate();
        expect($result->valid)->toBeTrue()
            ->and($result->meta?->keyType)->toBe('evp')
            ->and($result->normalized)->toBe('F81D4FAE-7DEC-11d0-A765-00A0C91E6BF6');
    });

    it('accepts digits and letters in every EVP group', function () {
        expect((new Pix('a1b2c3d4-e5f6-a7b8-c9d0-e1f2a3b4c5d6'))->isValid())->toBeTrue()
            ->and((new Pix('11111111-2222-3333-4444-555555555555'))->isValid())->toBeTrue()
            ->and((new Pix('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'))->isValid())->toBeTrue();
    });

    it('rejects an EVP with a wrong group, character or extra text', function () {
        foreach ([
            'x550e8400-e29b-41d4-a716-446655440000',
            '550e8400-e29b-41d4-a716-446655440000x',
            '550e840-e29b-41d4-a716-446655440000',
            '550e84000-e29b-41d4-a716-446655440000',
            '550e8400-e29-41d4-a716-446655440000',
            '550e8400-e29b-41d-a716-446655440000',
            '550e8400-e29b-41d4-a71-446655440000',
            '550e8400-e29b-41d4-a716-44665544000',
            '550e8400-e29b-41d4-a716-4466554400000',
            '550e8400-e29b-41d4-a716-44665544000g',
            '550e8400e29b41d4a716446655440000',
            '{550e8400-e29b-41d4-a716-446655440000}',
        ] as $bad) {
            expect((new Pix($bad))->validate()->reason)->toBe(ReasonCode::InvalidFormat);
        }
    });

    it('trims space, tab, line feed, carriage return, NUL and vertical tab on both ends', function () {
        foreach ([' ', "\t", "\n", "\r", "\0", "\v"] as $ws) {
            $result = (new Pix("{$ws}{$ws}pix@bcb.gov.br{$ws}"))->validate();
            expect($result->valid)->toBeTrue()
                ->and($result->normalized)->toBe('pix@bcb.gov.br');
        }
        expect((new Pix('  pix@bcb.gov.br  '))->isValid())->toBeTrue()
            ->and((new Pix(" \t52998224725\n"))->validate()->meta?->keyType)->toBe('cpf');
    });

    it('keeps any other surrounding character', function () {
        foreach (["\f", "\u{a0}", "\u{2028}", "\u{feff}", '_'] as $other) {
            $result = (new Pix("{$other}52998224725{$other}"))->validate();
            expect($result->reason)->toBe(ReasonCode::InvalidFormat)
                ->and($result->normalized)->toBe("{$other}52998224725{$other}");
        }
    });

    it('trims a value made only of whitespace down to the empty string', function () {
        expect((new Pix(" \t\n\r\0\v "))->strip())->toBe('')
            ->and((new Pix(" \t\n\r\0\v "))->validate()->reason)->toBe(ReasonCode::InvalidFormat)
            ->and((new Pix(''))->strip())->toBe('');
    });

    it('rejects a CPF or CNPJ key that fails its checksum with bad_check_digit', function () {
        expect((new Pix('52998224724'))->validate()->reason)->toBe(ReasonCode::BadCheckDigit)
            ->and((new Pix('84773274000104'))->validate()->reason)->toBe(ReasonCode::BadCheckDigit);
    });

    it('rejects a CPF or CNPJ key made of one repeated digit with bad_check_digit', function () {
        expect((new Pix('11111111111'))->validate()->reason)->toBe(ReasonCode::BadCheckDigit)
            ->and((new Pix('00000000000000'))->validate()->reason)->toBe(ReasonCode::BadCheckDigit);
    });

    it('takes CPF and CNPJ keys as digits only (no mask, no letters)', function () {
        foreach ([
            '529.982.247-25',
            '84.773.274/0001-03',
            '12ABC34501DE35',
            'a52998224725',
            '52998224725a',
            'a84773274000103',
            '84773274000103a',
            '5299822472',
            '529982247250',
            '5299822472500',
            '847732740001030',
        ] as $bad) {
            expect((new Pix($bad))->validate()->reason)->toBe(ReasonCode::InvalidFormat);
        }
    });

    it('rejects malformed keys with invalid_format', function () {
        foreach (['notanemail@', '+55', 'abc', '', '999.999.999-99', 'not-a-uuid-value'] as $bad) {
            expect((new Pix($bad))->validate()->reason)->toBe(ReasonCode::InvalidFormat);
        }
    });

    it('accepts an e-mail up to the 77-byte DICT limit and rejects 78', function () {
        expect((new Pix(str_repeat('a', 70) . '@x.com'))->isValid())->toBeTrue() // 76
            ->and((new Pix(str_repeat('a', 71) . '@x.com'))->isValid())->toBeTrue() // 77
            ->and((new Pix(str_repeat('a', 72) . '@x.com'))->validate()->reason)->toBe(ReasonCode::InvalidFormat); // 78
    });

    it('counts the e-mail length in bytes, as the TypeScript side does', function () {
        // 'é' ocupa dois bytes em UTF-8.
        expect((new Pix('é' . str_repeat('a', 69) . '@x.com'))->isValid())->toBeTrue() // 77 bytes
            ->and((new Pix('éé' . str_repeat('a', 68) . '@x.com'))->validate()->reason)->toBe(ReasonCode::InvalidFormat); // 78
    });

    it('rejects an e-mail without a local part, a domain or a dot after the domain', function () {
        foreach (['@bcb.gov.br', 'pix@', 'pix@bcb', 'pix@.br', 'pix@bcb.', 'pix@@bcb.br'] as $bad) {
            expect((new Pix($bad))->validate()->reason)->toBe(ReasonCode::InvalidFormat);
        }
    });

    it('rejects an e-mail with a second @ anywhere', function () {
        foreach (['a@b@c.d', '@a@b.c', 'a@b.c@', 'a@b.c@d', 'a@@b.c'] as $bad) {
            expect((new Pix($bad))->validate()->reason)->toBe(ReasonCode::InvalidFormat);
        }
    });

    it('rejects an e-mail with ASCII whitespace in any part', function () {
        foreach (["\t", "\n", "\v", "\f", "\r", ' '] as $ws) {
            foreach (["p{$ws}x@bcb.br", "pix@b{$ws}b.br", "pix@bcb.b{$ws}r"] as $bad) {
                expect((new Pix($bad))->validate()->reason)->toBe(ReasonCode::InvalidFormat);
            }
        }
    });

    it('accepts other characters in an e-mail, Unicode spaces included', function () {
        expect((new Pix('a.b+c@d-e.f.g'))->validate()->meta?->keyType)->toBe('email')
            ->and((new Pix('joão@exemplo.com.br'))->validate()->meta?->keyType)->toBe('email')
            ->and((new Pix("a\u{a0}b@c.d"))->validate()->meta?->keyType)->toBe('email');
    });

    it('accepts E.164 from 3 to 15 digits (phone key)', function () {
        expect((new Pix('+551'))->validate()->meta?->keyType)->toBe('phone') // 3 dígitos
            ->and((new Pix('+' . str_repeat('1', 15)))->validate()->meta?->keyType)->toBe('phone') // 15
            ->and((new Pix('+5511987654321'))->validate()->meta?->keyType)->toBe('phone')
            ->and((new Pix('+12025550123'))->validate()->meta?->keyType)->toBe('phone')
            ->and((new Pix('+90'))->validate()->reason)->toBe(ReasonCode::InvalidFormat) // 2 dígitos
            ->and((new Pix('+' . str_repeat('1', 16)))->validate()->reason)->toBe(ReasonCode::InvalidFormat); // 16
    });

    it('rejects a malformed phone key', function () {
        foreach (['+', '+0511987654321', '++5511987654321', '+5511987654321x', '+55 11 98765-4321', '+55a11987654321', '5511987654321+'] as $bad) {
            expect((new Pix($bad))->validate()->reason)->toBe(ReasonCode::InvalidFormat);
        }
    });

    it('meta is null for an invalid key', function () {
        expect((new Pix('abc'))->validate()->meta)->toBeNull();
    });

    it('allowList() and denyList() compare the trimmed key', function () {
        expect((new Pix('abc'))->allowList([' abc '])->isValid())->toBeTrue()
            ->and((new Pix('abc'))->allowList(['abc'])->validate()->meta)->toBeNull()
            ->and((new Pix(' pix@bcb.gov.br'))->denyList(['pix@bcb.gov.br'])->validate()->reason)->toBe(ReasonCode::Denied);
    });

    it('validateOrFail() throws with the pix document prefix', function () {
        expect(fn () => (new Pix('abc'))->validateOrFail())
            ->toThrow(ValidationException::class, 'pix: invalid_format')
            ->and((new Pix('pix@bcb.gov.br'))->validateOrFail())->toBeNull();
    });

    it('raw(), strip() and format() (no mask: the trimmed key)', function () {
        $pix = new Pix(' 52998224725 ');
        expect($pix->raw())->toBe(' 52998224725 ')
            ->and($pix->strip())->toBe('52998224725')
            ->and($pix->format())->toBe('52998224725');
    });

    it('answers a 1 MB input in linear time, without backtracking', function () {
        // Protege contra uma expressão regular com backtracking: a execução levaria minutos
        // ou terminaria num erro de limite de backtracking do PCRE.
        $mb = 1024 * 1024;
        foreach ([
            str_repeat('1', $mb),
            str_repeat(' ', $mb),
            str_repeat(' ', $mb) . 'x' . str_repeat(' ', $mb),
            '+' . str_repeat('1', $mb),
            str_repeat('a@', $mb / 2),
            str_repeat('a.', $mb / 2) . '@b.c',
            str_repeat('0-', $mb / 2),
            str_repeat("\xff", $mb),
        ] as $value) {
            $pix = (new Pix($value))->denyList(['0'])->allowList(['1']);
            expect($pix->validate()->reason)->toBe(ReasonCode::InvalidFormat);
        }
    });
});

describe('Pix static shortcuts', function () {
    it('validateValue()', function () {
        $result = Pix::validateValue(' +5511987654321 ');
        expect($result->valid)->toBeTrue()
            ->and($result->normalized)->toBe('+5511987654321')
            ->and($result->meta)->toEqual(new DocumentMeta(keyType: 'phone'))
            ->and(Pix::validateValue('abc')->reason)->toBe(ReasonCode::InvalidFormat);
    });

    it('isValidValue()', function () {
        expect(Pix::isValidValue('pix@bcb.gov.br'))->toBeTrue()
            ->and(Pix::isValidValue('52998224724'))->toBeFalse();
    });

    it('formatValue()', function () {
        expect(Pix::formatValue(' 52998224725 '))->toBe('52998224725');
    });

    it('stripValue()', function () {
        expect(Pix::stripValue("\tpix@bcb.gov.br\n"))->toBe('pix@bcb.gov.br');
    });
});
