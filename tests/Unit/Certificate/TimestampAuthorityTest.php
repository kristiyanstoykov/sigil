<?php

declare(strict_types=1);

namespace App\Tests\Unit\Certificate;

use App\Certificate\Algorithm\EcdsaP384Sha384;
use App\Certificate\Algorithm\MlDsa65;
use App\Certificate\Algorithm\SignatureAlgorithmRegistry;
use App\Certificate\Service\Pkcs11TokenManager;
use App\Certificate\Service\SuiteCredentials;
use App\Certificate\Service\TimestampAuthority;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/** ADR-016: the archive TSA key signs for 3 years, then the newest generation takes over. */
final class TimestampAuthorityTest extends TestCase
{
    public function testTheKeyIsDueExactlyAtTheEndOfItsUsePeriod(): void
    {
        $tsa = $this->authority('2029-11-27 23:59:59', []);
        self::assertFalse($tsa->isDue('sigil-tsa-20261128'));

        $tsa = $this->authority('2029-11-28 00:00:00', []);
        self::assertTrue($tsa->isDue('sigil-tsa-20261128'));
        self::assertTrue($tsa->isDue('sigil-tsa-garbage'), 'an unreadable label is never trusted as current');
    }

    public function testTheNewestGenerationIsCurrentAndOtherTokensAreIgnored(): void
    {
        $tsa = $this->authority('2026-11-28', ['sigil-ca', 'sigil-tsa-20231101', 'sigil-tsa-20261128', 'crt-01ABC']);
        self::assertSame('sigil-tsa-20261128', $tsa->currentLabel());

        self::assertNull($this->authority('2026-11-28', ['sigil-ca'])->currentLabel());
    }

    /** @param list<string> $tokens */
    private function authority(string $now, array $tokens): TimestampAuthority
    {
        $manager = $this->createStub(Pkcs11TokenManager::class);
        $manager->method('tokenLabels')->willReturn($tokens);

        return new TimestampAuthority(
            $manager,
            new SuiteCredentials('/nonexistent'),
            new SignatureAlgorithmRegistry([new EcdsaP384Sha384(), new MlDsa65()], EcdsaP384Sha384::ID),
            new MockClock($now, 'UTC'),
            'pin',
        );
    }
}
