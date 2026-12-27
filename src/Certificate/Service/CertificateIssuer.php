<?php

declare(strict_types=1);

namespace App\Certificate\Service;

use App\AuditLog\AuditLoggerInterface;
use App\AuditLog\Enum\AuditSeverity;
use App\Certificate\Algorithm\MlDsa65;
use App\Certificate\Algorithm\SignatureAlgorithmInterface;
use App\Certificate\Algorithm\SignatureAlgorithmRegistry;
use App\Certificate\Entity\Certificate;
use App\Certificate\Repository\CertificateRepository;
use App\Core\Entity\User;
use App\Core\Exception\DomainException;
use App\Core\Process\DriverException;
use App\Core\Process\JsonDriver;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Issues per-user X.509 certificates: fresh PKCS#11 token, in-token keypair,
 * CA-signed certificate via the Python driver (bin/issue_cert.py). The CA
 * key never leaves its token; the user key never leaves the new token; the
 * PIN is hashed (Argon2id) and discarded (ADR-005/ADR-008).
 */
class CertificateIssuer
{
    private const string KEY_LABEL = 'sign';
    private const string KEY_ID = '01';
    private const int USER_CERT_DAYS = 365;
    public const int CA_CERT_DAYS = 1825; // 5 years
    public const int SEAL_CERT_DAYS = 1095; // 3 years

    public function __construct(
        private readonly Pkcs11TokenManager $tokens,
        private readonly SignatureAlgorithmRegistry $algorithms,
        private readonly CertificateRepository $certificates,
        private readonly EntityManagerInterface $em,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly ClockInterface $clock,
        #[Autowire(env: 'PKCS11_MODULE')]
        private readonly string $modulePath,
        #[Autowire(env: 'SIGIL_CA_PIN')]
        private readonly string $caPin,
        #[Autowire(env: 'SIGIL_SEAL_PIN')]
        private readonly string $sealPin,
        private readonly JsonDriver $driver,
        private readonly SuiteCredentials $credentials,
        private readonly PinHasher $pinHasher,
        private readonly CrlPublisher $crl,
        private readonly TimestampAuthority $tsa,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire(env: 'SIGIL_TSA_PIN')]
        private readonly string $tsaPin,
    ) {
    }

    public function issueForUser(User $user, #[\SensitiveParameter] string $pin): Certificate
    {
        PinPolicy::assert($pin);

        if ($this->certificates->countActiveForUser($user) >= Certificate::MAX_PER_USER) {
            throw new DomainException(sprintf('You already have the maximum of %d certificates.', Certificate::MAX_PER_USER));
        }
        // The active suite's CA issues the active suite's keys - one chain, one
        // suite, so an ML-DSA certificate never hangs off a classical root.
        $algorithm = $this->algorithms->active();
        $caCertPath = $this->credentials->caCertPath($algorithm);
        if (!is_file($caCertPath)) {
            throw new DomainException(sprintf('The %s certificate authority is not initialized (run sigil:ca:init).', $algorithm->label()));
        }

        $tokenLabel = 'crt-'.Uuid::v7()->toBase32();

        try {
            $this->tokens->initToken($tokenLabel, $pin);
            $this->tokens->generateKeyPair($tokenLabel, $algorithm, self::KEY_LABEL, self::KEY_ID, $pin);

            $result = $this->runDriver([
                'mode' => 'issue',
                'module' => $this->modulePath,
                'signer' => [
                    'token_label' => $this->credentials->caTokenLabel($algorithm),
                    'key_label' => self::KEY_LABEL,
                    'pin' => $this->caPin,
                ],
                'subject' => $this->subjectFor($user),
                'validity_days' => self::USER_CERT_DAYS,
                'issuer_cert_pem' => (string) file_get_contents($caCertPath),
                'subject_pubkey' => [
                    'token_label' => $tokenLabel,
                    'key_label' => self::KEY_LABEL,
                ],
                'subject_algorithm' => $algorithm->toDriverSpec(),
                'issuer_algorithm' => $algorithm->toDriverSpec(),
                'crl_url' => $this->crlUrl($algorithm),
            ]);

            $this->tokens->writeCertificate(
                $tokenLabel,
                self::pemToDer($result['certificate_pem']),
                self::KEY_LABEL,
                self::KEY_ID,
                $pin,
            );

            $certificate = new Certificate(
                user: $user,
                serialNumber: $result['serial_number'],
                subjectDn: $result['subject_dn'],
                certificatePem: $result['certificate_pem'],
                notBefore: new \DateTimeImmutable($result['not_before']),
                notAfter: new \DateTimeImmutable($result['not_after']),
                algorithmId: $algorithm->id(),
                tokenLabel: $tokenLabel,
                keyLabel: self::KEY_LABEL,
                pinHash: $this->pinHasher->hash($pin),
            );

            $this->em->persist($certificate);
            $this->em->flush();
        } catch (\Throwable $e) {
            // never leave an orphaned token with a live keypair behind
            try {
                $this->tokens->deleteToken($tokenLabel);
            } catch (\Throwable) {
                // token may not exist yet; the original failure matters more
            }

            throw $e;
        }

        $this->auditLogger->log(
            action: 'certificate.issued',
            actor: $user,
            payload: [
                'serialNumber' => $certificate->getSerialNumber(),
                'subjectDn' => $certificate->getSubjectDn(),
                'algorithm' => $algorithm->id(),
                'notAfter' => $certificate->getNotAfter()->format(\DateTimeInterface::ATOM),
            ],
            subjectType: 'Certificate',
            subjectId: $certificate->getId()->toRfc4122(),
        );

        return $certificate;
    }

    public function revoke(Certificate $certificate, User $actor, string $reason): void
    {
        if (null !== $certificate->getRevokedAt()) {
            throw new DomainException('This certificate is already revoked.');
        }

        // The decision and its audit entry commit together, before the token is
        // touched: revocation is effective from here whatever happens below.
        $this->em->wrapInTransaction(function () use ($certificate, $actor, $reason): void {
            $certificate->revoke($this->now(), $reason);
            $this->em->flush();

            $this->auditLogger->log(
                action: 'certificate.revoked',
                actor: $actor,
                payload: ['serialNumber' => $certificate->getSerialNumber(), 'reason' => $reason],
                subjectType: 'Certificate',
                subjectId: $certificate->getId()->toRfc4122(),
                severity: AuditSeverity::Warning,
            );
        });

        $this->crl->republishFor($certificate);

        // Destroying the key is housekeeping: the signing gate already refuses a
        // revoked certificate, so a failure here is recorded, not raised.
        try {
            $this->tokens->deleteToken($certificate->getTokenLabel());
        } catch (\Throwable $e) {
            $this->auditLogger->log(
                action: 'certificate.token_cleanup_failed',
                actor: $actor,
                payload: ['serialNumber' => $certificate->getSerialNumber(), 'tokenLabel' => $certificate->getTokenLabel(), 'error' => $e::class],
                subjectType: 'Certificate',
                subjectId: $certificate->getId()->toRfc4122(),
                severity: AuditSeverity::Warning,
            );
        }
    }

    /** Whether the active suite's CA is provisioned. */
    public function hasCa(): bool
    {
        return is_file($this->credentials->caCertPath($this->algorithms->active()));
    }

    /** Whether the active suite's seal is provisioned. */
    public function hasSeal(): bool
    {
        return is_file($this->credentials->sealCertPath($this->algorithms->active()));
    }

    /**
     * CA bootstrap (sigil:ca:init) for the active suite, or for $suite (the
     * archive TSA always needs the ML-DSA one). Refuses to touch an existing CA;
     * a different suite gets its own token and file (ADR-014).
     */
    public function bootstrapCa(?SignatureAlgorithmInterface $suite = null): string
    {
        $algorithm = $suite ?? $this->algorithms->active();
        $caTokenLabel = $this->credentials->caTokenLabel($algorithm);
        $caCertPath = $this->credentials->caCertPath($algorithm);

        if (is_file($caCertPath)) {
            throw new DomainException('CA already initialized - refusing to overwrite.');
        }

        // token survives (named volume) but var/ was wiped: re-export the
        // CA cert stored in the token instead of failing or re-keying
        if ($this->tokens->tokenExists($caTokenLabel)) {
            $der = $this->tokens->readCertificate($caTokenLabel, self::KEY_LABEL);
            $this->writeCertFile($caCertPath, self::derToPem($der));

            return $caCertPath;
        }

        $this->tokens->initToken($caTokenLabel, $this->caPin);
        $this->tokens->generateKeyPair($caTokenLabel, $algorithm, self::KEY_LABEL, self::KEY_ID, $this->caPin);

        $result = $this->runDriver([
            'mode' => 'ca-selfsign',
            'module' => $this->modulePath,
            'signer' => [
                'token_label' => $caTokenLabel,
                'key_label' => self::KEY_LABEL,
                'pin' => $this->caPin,
            ],
            'subject' => [
                'country_name' => 'BG',
                'organization_name' => 'Sigil',
                // The suite is part of the name: a verifier's trust store may
                // hold one root per suite, and they must not look like one CA.
                'common_name' => sprintf('Sigil Signum Veritatis CA (%s)', strtoupper($algorithm->slug())),
            ],
            'validity_days' => self::CA_CERT_DAYS,
            'subject_algorithm' => $algorithm->toDriverSpec(),
            'issuer_algorithm' => $algorithm->toDriverSpec(),
        ]);

        // store the cert in the token too, so the PEM file can always be
        // re-exported if var/ is wiped (container recreation)
        $this->tokens->writeCertificate(
            $caTokenLabel,
            self::pemToDer($result['certificate_pem']),
            self::KEY_LABEL,
            self::KEY_ID,
            $this->caPin,
        );
        $this->writeCertFile($caCertPath, $result['certificate_pem']);

        $this->auditLogger->log(
            action: 'certificate.ca_initialized',
            payload: ['serialNumber' => $result['serial_number'], 'subjectDn' => $result['subject_dn'], 'algorithm' => $algorithm->id()],
            severity: AuditSeverity::Warning,
        );

        return $caCertPath;
    }

    /**
     * Seal bootstrap (sigil:seal:init). The seal is the application's own
     * signing credential - it seals delivery receipts, which are Sigil's
     * attestation about a delivery rather than any person's signature
     * (ADR-012). What makes it a seal is the subject and the policy, not the
     * key usage: an organisation, with no natural person behind it.
     */
    public function bootstrapSeal(): string
    {
        $algorithm = $this->algorithms->active();
        $sealTokenLabel = $this->credentials->sealTokenLabel($algorithm);
        $sealCertPath = $this->credentials->sealCertPath($algorithm);
        $caCertPath = $this->credentials->caCertPath($algorithm);

        if (is_file($sealCertPath)) {
            throw new DomainException('Seal already initialized - refusing to overwrite.');
        }
        if (!is_file($caCertPath)) {
            throw new DomainException(sprintf('The %s certificate authority is not initialized (run sigil:ca:init).', $algorithm->label()));
        }

        // Same recovery as the CA: the token is on a named volume, var/ is not.
        if ($this->tokens->tokenExists($sealTokenLabel)) {
            $der = $this->tokens->readCertificate($sealTokenLabel, self::KEY_LABEL);
            $this->writeCertFile($sealCertPath, self::derToPem($der));

            return $sealCertPath;
        }

        $this->tokens->initToken($sealTokenLabel, $this->sealPin);
        $this->tokens->generateKeyPair($sealTokenLabel, $algorithm, self::KEY_LABEL, self::KEY_ID, $this->sealPin);

        $result = $this->runDriver([
            'mode' => 'issue',
            'profile' => 'seal',
            'module' => $this->modulePath,
            'signer' => [
                'token_label' => $this->credentials->caTokenLabel($algorithm),
                'key_label' => self::KEY_LABEL,
                'pin' => $this->caPin,
            ],
            'subject' => [
                'country_name' => 'BG',
                'organization_name' => 'Sigil',
                'common_name' => 'Sigil Signum Veritatis Delivery Seal',
            ],
            'validity_days' => self::SEAL_CERT_DAYS,
            'issuer_cert_pem' => (string) file_get_contents($caCertPath),
            'subject_pubkey' => [
                'token_label' => $sealTokenLabel,
                'key_label' => self::KEY_LABEL,
            ],
            'subject_algorithm' => $algorithm->toDriverSpec(),
            'issuer_algorithm' => $algorithm->toDriverSpec(),
            'crl_url' => $this->crlUrl($algorithm),
        ]);

        $this->tokens->writeCertificate(
            $sealTokenLabel,
            self::pemToDer($result['certificate_pem']),
            self::KEY_LABEL,
            self::KEY_ID,
            $this->sealPin,
        );
        $this->writeCertFile($sealCertPath, $result['certificate_pem']);

        $this->auditLogger->log(
            action: 'certificate.seal_initialized',
            payload: ['serialNumber' => $result['serial_number'], 'subjectDn' => $result['subject_dn'], 'algorithm' => $algorithm->id()],
            severity: AuditSeverity::Warning,
        );

        return $sealCertPath;
    }

    /**
     * Archive TSA bootstrap and rotation (sigil:tsa:init, ADR-016). Idempotent:
     * provisions the ML-DSA CA if absent, then a TSA key + certificate unless the
     * current key is still inside its use period. A rotation destroys the older
     * keys - their certificates live on inside every timestamp they signed.
     *
     * @return string|null the new token's label, or null when nothing was due
     */
    public function bootstrapTsa(): ?string
    {
        $suite = $this->algorithms->get(MlDsa65::ID);
        $caCertPath = $this->credentials->caCertPath($suite);
        if (!is_file($caCertPath)) {
            $this->bootstrapCa($suite);
        }

        $previous = $this->tsa->currentLabel();
        if (null !== $previous && !$this->tsa->isDue($previous, TimestampAuthority::ROTATE_EARLY_DAYS)) {
            return null;
        }

        $caCertPem = (string) file_get_contents($caCertPath);
        $caExpires = (int) (openssl_x509_parse($caCertPem)['validTo_time_t'] ?? 0);
        $days = min(TimestampAuthority::CERT_DAYS, intdiv($caExpires - $this->now()->getTimestamp(), 86400));
        if ($caExpires <= $this->now()->modify(sprintf('+%d years', TimestampAuthority::KEY_USE_YEARS))->getTimestamp()) {
            throw new DomainException('The ML-DSA CA expires before a new archive TSA key would end its use period; renew the CA first.');
        }

        $label = TimestampAuthority::TOKEN_PREFIX.$this->now()->format('Ymd');
        $created = false;
        try {
            $this->tokens->initToken($label, $this->tsaPin);
            $created = true;
            $this->tokens->generateKeyPair($label, $suite, self::KEY_LABEL, self::KEY_ID, $this->tsaPin);
            $result = $this->issueTsaCertificate($label, $suite, $caCertPem, $days);
            $this->tokens->writeCertificate($label, self::pemToDer($result['certificate_pem']), self::KEY_LABEL, self::KEY_ID, $this->tsaPin);
        } catch (\Throwable $e) {
            // A half-built token would read as the current, not-yet-due key. Only
            // ours: if initToken itself failed, a token of that name may be another process's.
            if ($created) {
                $this->tokens->deleteToken($label);
            }

            throw $e;
        }
        $this->writeCertFile($this->credentials->tsaCertPath($label), $result['certificate_pem']);

        foreach ($this->tokens->tokenLabels() as $other) {
            if ($other !== $label && str_starts_with($other, TimestampAuthority::TOKEN_PREFIX)) {
                $this->tokens->deleteToken($other);
            }
        }

        $this->auditLogger->log(
            action: 'certificate.tsa_initialized',
            payload: ['serialNumber' => $result['serial_number'], 'tokenLabel' => $label, 'replaces' => $previous, 'notAfter' => $result['not_after']],
            severity: AuditSeverity::Warning,
        );

        return $label;
    }

    /**
     * @return array{certificate_pem: string, serial_number: string, subject_dn: string, not_before: string, not_after: string}
     */
    private function issueTsaCertificate(string $label, SignatureAlgorithmInterface $suite, string $caCertPem, int $days): array
    {
        return $this->runDriver([
            'mode' => 'issue',
            'profile' => 'tsa',
            'module' => $this->modulePath,
            'signer' => [
                'token_label' => $this->credentials->caTokenLabel($suite),
                'key_label' => self::KEY_LABEL,
                'pin' => $this->caPin,
            ],
            'subject' => [
                'country_name' => 'BG',
                'organization_name' => 'Sigil',
                'common_name' => 'Sigil Signum Veritatis Archive TSA',
            ],
            'validity_days' => $days,
            'issuer_cert_pem' => $caCertPem,
            'subject_pubkey' => ['token_label' => $label, 'key_label' => self::KEY_LABEL],
            'subject_algorithm' => $suite->toDriverSpec(),
            'issuer_algorithm' => $suite->toDriverSpec(),
            'crl_url' => $this->crlUrl($suite),
        ]);
    }

    private function crlUrl(SignatureAlgorithmInterface $suite): string
    {
        return $this->urls->generate('app_crl', ['slug' => $suite->slug()], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * @return array<string, string>
     */
    private function subjectFor(User $user): array
    {
        return array_filter([
            'country_name' => 'BG',
            'organization_name' => $user->getCompany(),
            'organizational_unit_name' => $user->getPosition(),
            'common_name' => trim($user->getFirstName().' '.$user->getLastName()),
        ]);
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array{certificate_pem: string, serial_number: string, subject_dn: string, not_before: string, not_after: string}
     */
    private function runDriver(#[\SensitiveParameter] array $request): array
    {
        try {
            /** @var array{certificate_pem: string, serial_number: string, subject_dn: string, not_before: string, not_after: string} $response */
            $response = $this->driver->run('issue_cert.py', $request, timeout: 60);

            return $response;
        } catch (DriverException $e) {
            $this->auditLogger->log(
                action: 'certificate.issuance_failed',
                payload: ['error' => $e->error],
                severity: AuditSeverity::Critical,
            );

            throw new DomainException('Certificate issuance failed.');
        }
    }

    private function writeCertFile(string $path, string $pem): void
    {
        $dir = \dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
            throw new DomainException('Could not create CA directory.');
        }
        file_put_contents($path, $pem);
    }

    private static function derToPem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n"
            .chunk_split(base64_encode($der), 64, "\n")
            ."-----END CERTIFICATE-----\n";
    }

    private static function pemToDer(string $pem): string
    {
        $base64 = preg_replace('/-----[^-]+-----|\s/', '', $pem);
        $der = base64_decode((string) $base64, true);
        if (false === $der) {
            throw new DomainException('Driver returned an invalid certificate PEM.');
        }

        return $der;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
    }
}
