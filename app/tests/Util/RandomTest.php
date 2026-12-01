<?php

namespace App\Tests\Util;

use App\Util\Random;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RandomTest extends TestCase
{
    public function testGenerateReturnsAStringOfTheGivenLength(): void
    {
        self::assertSame(22, strlen(Random::generate(22)));
    }

    public function testGenerateReturnsOnlyCharactersOfTheAlphabet(): void
    {
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', Random::generate(1000));
    }

    public function testGenerateReturnsADifferentStringOnEachCall(): void
    {
        self::assertNotSame(Random::generate(22), Random::generate(22));
    }

    #[DataProvider('invalidLengthProvider')]
    public function testGenerateRefusesAnInvalidLength(int $length): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Random::generate($length);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidLengthProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
        ];
    }
}
