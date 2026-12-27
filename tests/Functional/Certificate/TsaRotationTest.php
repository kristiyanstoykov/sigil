<?php

declare(strict_types=1);

namespace App\Tests\Functional\Certificate;

use App\AuditLog\AuditLoggerInterface;
use App\Certificate\Algorithm\EcdsaP384Sha384;
use App\Certificate\Algorithm\MlDsa65;
use App\Certificate\Algorithm\SignatureAlgorithmRegistry;
use App\Certificate\Repository\CertificateRepository;
use App\Certificate\Service\CertificateIssuer;
use App\Certificate\Service\CrlPublisher;
use App\Certificate\Service\PinHasher;
use App\Certificate\Service\Pkcs11TokenManager;
use App\Certificate\Service\SuiteCredentials;
use App\Certificate\Service\TimestampAuthority;
use App\Core\Exception\DomainException;
use App\Core\Process\JsonDriver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * ADR-016: bootstrapTsa() destroys keys, so its bookkeeping is pinned here - on a
 * fake token list and a fake issuance driver, never on the shared kryoptic tokens
 * (a rotation there would take the real TSA key from every parallel test).
 */
final class TsaRotationTest extends KernelTestCase
{
    /** @var list<string> */
    private array $tokens = ['sigil-ca', 'sigil-ca-ml-dsa-65'];
    private ?\Throwable $failKeyGeneration = null;
    private ?\Throwable $failInit = null;
    /** @var list<string> */
    private array $deleted = [];
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sigil-tsa-rotation-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/ca', 0700, true);
        // A long-lived stand-in CA: rotation needs one that outlives the next key's use.
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'Stand-in CA'], $key);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $ca = openssl_csr_sign($csr, null, $key, 7300);
        self::assertNotFalse($ca);
        openssl_x509_export($ca, $pem);
        file_put_contents($this->dir.'/ca/ca-ml-dsa-65.crt', $pem);
        // The driver answers with that same PEM; only its shape matters here.
        file_put_contents($this->dir.'/issue_cert.py', sprintf(
            "import json\nprint(json.dumps({'ok': True, 'certificate_pem': open(%s).read(), 'serial_number': '01', 'subject_dn': 'CN=TSA', 'not_before': '', 'not_after': ''}))\n",
            var_export($this->dir.'/ca/ca-ml-dsa-65.crt', true),
        ));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    public function testItProvisionsOnceThenRotatesEarlyAndDestroysOnlyTheOldKey(): void
    {
        $clock = new MockClock('2026-11-28 10:00:00', 'UTC');
        $issuer = $this->issuer($clock);

        self::assertSame('sigil-tsa-20261128', $issuer->bootstrapTsa());
        self::assertNull($issuer->bootstrapTsa(), 'a current key is left alone');

        // 29 days before the 3 years end: inside the early-rotation window.
        $clock->modify('2029-10-30 04:00:00');
        self::assertSame('sigil-tsa-20291030', $issuer->bootstrapTsa());
        self::assertSame(['sigil-tsa-20261128'], $this->deleted, 'the old key is destroyed, nothing else');
        self::assertSame(['sigil-ca', 'sigil-ca-ml-dsa-65', 'sigil-tsa-20291030'], $this->tokens);
        self::assertNull($issuer->bootstrapTsa());
    }

    public function testAHalfBuiltTokenIsRemovedButANameItNeverOwnedIsNot(): void
    {
        $issuer = $this->issuer(new MockClock('2026-11-28', 'UTC'));

        $this->failKeyGeneration = new DomainException('keygen failed');
        try {
            $issuer->bootstrapTsa();
            self::fail('expected the key generation failure');
        } catch (DomainException) {
        }
        self::assertSame(['sigil-tsa-20261128'], $this->deleted, 'its own half-built token goes');

        // initToken refusing means the name is someone else's - e.g. the other container's build.
        $this->failKeyGeneration = null;
        $this->failInit = new DomainException('slot already exists');
        $this->deleted = [];
        try {
            $issuer->bootstrapTsa();
            self::fail('expected the init failure');
        } catch (DomainException) {
        }
        self::assertSame([], $this->deleted);
    }

    private function issuer(MockClock $clock): CertificateIssuer
    {
        $c = static::getContainer();
        $manager = $this->createStub(Pkcs11TokenManager::class);
        $manager->method('tokenLabels')->willReturnCallback(fn (): array => $this->tokens);
        $manager->method('initToken')->willReturnCallback(function (string $label): void {
            if (null !== $this->failInit) {
                throw $this->failInit;
            }
            $this->tokens[] = $label;
        });
        $manager->method('generateKeyPair')->willReturnCallback(function (): void {
            if (null !== $this->failKeyGeneration) {
                throw $this->failKeyGeneration;
            }
        });
        $manager->method('deleteToken')->willReturnCallback(function (string $label): void {
            $this->deleted[] = $label;
            $this->tokens = array_values(array_diff($this->tokens, [$label]));
        });

        $algorithms = new SignatureAlgorithmRegistry([new EcdsaP384Sha384(), new MlDsa65()], EcdsaP384Sha384::ID);
        $credentials = new SuiteCredentials($this->dir.'/ca');

        return new CertificateIssuer(
            $manager,
            $algorithms,
            $c->get(CertificateRepository::class),
            $c->get(EntityManagerInterface::class),
            $c->get(AuditLoggerInterface::class),
            $clock,
            'unused-module',
            'ca-pin',
            'seal-pin',
            new JsonDriver($this->dir),
            $credentials,
            $c->get(PinHasher::class),
            $c->get(CrlPublisher::class),
            new TimestampAuthority($manager, $credentials, $algorithms, $clock, 'tsa-pin'),
            $c->get(UrlGeneratorInterface::class),
            'tsa-pin',
        );
    }
}
