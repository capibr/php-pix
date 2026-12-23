<?php

declare(strict_types=1);

use Capibr\Cnpj\Cnpj;
use Capibr\Core\Support\Random;
use Capibr\Cpf\Cpf;
use Capibr\Pix\Pix;

/**
 * Makes Random::randomInt() return $numbers in order, then fall back to random_int().
 * Returns the list of [min, max] ranges it was asked for.
 *
 * @param list<int> $numbers
 * @return ArrayObject<int, array{int, int}>
 */
function pixDraw(array $numbers): ArrayObject
{
    /** @var ArrayObject<int, array{int, int}> $calls */
    $calls = new ArrayObject();
    Random::useSource(function (int $min, int $max) use ($numbers, $calls): int {
        $i = count($calls);
        $calls->append([$min, $max]);

        return $numbers[$i] ?? random_int($min, $max);
    });

    return $calls;
}

afterEach(function () {
    Random::useSource(null);
});

describe('Pix::generate()', function () {
    foreach (['cpf', 'cnpj', 'email', 'phone', 'evp'] as $type) {
        it("generates valid {$type} keys detected as {$type} (100 samples)", function () use ($type) {
            for ($i = 0; $i < 100; $i++) {
                $result = Pix::validateValue(Pix::generate($type));
                expect($result->valid)->toBeTrue()
                    ->and($result->meta?->keyType)->toBe($type);
            }
        });
    }

    it('generates a lower-case version-4 UUID by default', function () {
        for ($i = 0; $i < 50; $i++) {
            expect(Pix::generate())
                ->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
        }
    });

    it('uses the documented shapes', function () {
        $cpf = Pix::generate('cpf');
        $cnpj = Pix::generate('cnpj');
        expect($cpf)->toMatch('/^\d{11}$/')
            ->and(Cpf::isValidValue($cpf))->toBeTrue()
            ->and($cnpj)->toMatch('/^\d{14}$/')
            ->and(Cnpj::isValidValue($cnpj))->toBeTrue()
            ->and(Pix::generate('email'))->toMatch('/^pix\d{8}@example\.com$/')
            ->and(Pix::generate('phone'))->toMatch('/^\+55[1-9]{2}9\d{8}$/');
    });

    it('builds the e-mail from eight random digits', function () {
        $calls = pixDraw([5, 2, 9, 9, 8, 2, 2, 4]);

        expect(Pix::generate('email'))->toBe('pix52998224@example.com')
            ->and($calls->getArrayCopy())->toBe(array_fill(0, 8, [0, 9]));
    });

    it('builds the phone from an area code, a 9 and eight random digits', function () {
        $calls = pixDraw([0, 8, 7, 6, 5, 4, 3, 2, 1]);
        expect(Pix::generate('phone'))->toBe('+5511987654321')
            ->and($calls->getArrayCopy())->toBe([[0, 66], ...array_fill(0, 8, [0, 9])]);

        pixDraw([66, 0, 0, 0, 0, 0, 0, 0, 0]);
        expect(Pix::generate('phone'))->toBe('+5599900000000');
    });

    it('uses every real area code (DDD) and no other in phone keys', function () {
        $seen = [];
        for ($i = 0; $i < 3000; $i++) {
            $seen[substr(Pix::generate('phone'), 3, 2)] = true;
        }
        $codes = array_map('strval', array_keys($seen));
        sort($codes);

        expect($codes)->toBe(explode(' ', '11 12 13 14 15 16 17 18 19 21 22 24 27 28 31 32 33 34 35 37 38 41 42 43 44 45 46 47 48 49 51 53 54 55 61 62 63 64 65 66 67 68 69 71 73 74 75 77 79 81 82 83 84 85 86 87 88 89 91 92 93 94 95 96 97 98 99'));
    });

    it('builds the random key from hexadecimal digits, version 4 and a variant', function () {
        // The variant first, then 30 hexadecimal digits (8 + 4 + 3 + 3 + 12).
        $hex = [];
        for ($i = 0; $i < 30; $i++) {
            $hex[] = $i % 16;
        }
        $calls = pixDraw([0, ...$hex]);

        expect(Pix::generate('evp'))->toBe('01234567-89ab-4cde-8f01-23456789abcd')
            ->and($calls->getArrayCopy())->toBe([[0, 3], ...array_fill(0, 30, [0, 15])]);
    });

    it('draws the variant from 8, 9, a and b', function () {
        foreach (['8', '9', 'a', 'b'] as $i => $variant) {
            pixDraw([$i, ...array_fill(0, 30, 15)]);
            expect(Pix::generate('evp'))->toBe("ffffffff-ffff-4fff-{$variant}fff-ffffffffffff");
        }
    });

    it('covers every UUID variant digit', function () {
        $variants = [];
        for ($i = 0; $i < 400; $i++) {
            $variants[Pix::generate('evp')[19]] = true;
        }
        $keys = array_map('strval', array_keys($variants));
        sort($keys);
        expect($keys)->toBe(['8', '9', 'a', 'b']);
    });

    it('throws an InvalidArgumentException for an unknown type', function () {
        expect(fn () => Pix::generate('iban'))
            ->toThrow(InvalidArgumentException::class, 'Unknown PIX key type: iban');
    });
});
