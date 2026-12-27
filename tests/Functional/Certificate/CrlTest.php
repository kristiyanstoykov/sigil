<?php

declare(strict_types=1);

namespace App\Tests\Functional\Certificate;

use App\Certificate\Entity\Certificate;
use App\Certificate\Service\CertificateIssuer;
use App\Certificate\Service\CrlPublisher;
use App\Certificate\Service\Pkcs11TokenManager;
use App\Tests\Functional\AuthWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Process\Process;

/**
 * ADR-016: each suite's CA publishes a signed CRL at the URL every issued
 * certificate names, rebuilt on revoke, hold and resume.
 */
final class CrlTest extends AuthWebTestCase
{
    private const PIN = 'Crl-PIN-2026!';

    /** @var list<string> */
    private array $tokensToCleanUp = [];

    protected function tearDown(): void
    {
        $manager = static::getContainer()->get(Pkcs11TokenManager::class);
        foreach ($this->tokensToCleanUp as $label) {
            try {
                $manager->deleteToken($label);
            } catch (\Throwable) {
            }
        }
        parent::tearDown();
    }

    public function testTheCrlIsPublicAndSignedByTheCa(): void
    {
        $this->client->request('GET', '/crl/ecdsa-p384.crl');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pkix-crl');
        self::assertStringContainsString('verify OK', $this->openssl((string) $this->client->getResponse()->getContent(), '-verify'));
    }

    public function testAnUnknownSuiteIsNotFound(): void
    {
        $this->client->request('GET', '/crl/rsa-2048.crl');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnIssuedCertificateNamesTheCrlAndARevocationListsIt(): void
    {
        $certificate = $this->issue();

        $extensions = openssl_x509_parse($certificate->getCertificatePem())['extensions'] ?? [];
        self::assertStringContainsString('/crl/ecdsa-p384.crl', $extensions['crlDistributionPoints'] ?? '');

        static::getContainer()->get(CertificateIssuer::class)->revoke($certificate, $certificate->getUser(), Certificate::REVOCATION_CESSATION_OF_OPERATION);

        $text = $this->currentCrlText();
        self::assertStringContainsString(strtoupper($certificate->getSerialNumber()), strtoupper($text));
        self::assertStringContainsString('Cessation Of Operation', $text);
    }

    public function testAHoldIsListedUntilItIsReleased(): void
    {
        $certificate = $this->issue();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $crl = static::getContainer()->get(CrlPublisher::class);

        $certificate->hold(new \DateTimeImmutable('+1 day'));
        $em->flush();
        $crl->republishFor($certificate);
        self::assertStringContainsString('Certificate Hold', $this->currentCrlText());

        $certificate->releaseHold();
        $em->flush();
        $crl->republishFor($certificate);
        self::assertStringNotContainsString(strtoupper($certificate->getSerialNumber()), strtoupper($this->currentCrlText()));
    }

    private function issue(): Certificate
    {
        $user = $this->createUser($this->uniqueEmail('crl'));
        $certificate = static::getContainer()->get(CertificateIssuer::class)->issueForUser($user, self::PIN);
        $this->tokensToCleanUp[] = $certificate->getTokenLabel();

        return $certificate;
    }

    private function currentCrlText(): string
    {
        $this->client->request('GET', '/crl/ecdsa-p384.crl');

        return $this->openssl((string) $this->client->getResponse()->getContent(), '-text');
    }

    private function openssl(string $der, string $flag): string
    {
        $projectDir = (string) static::getContainer()->getParameter('kernel.project_dir');
        $process = new Process(['openssl', 'crl', '-inform', 'DER', '-noout', $flag, '-CAfile', $projectDir.'/var/ca/ca.crt']);
        $process->setInput($der);
        $process->run();

        return $process->getOutput().$process->getErrorOutput();
    }
}
