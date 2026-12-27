<?php

declare(strict_types=1);

namespace App\Certificate\Service;

use App\AuditLog\AuditLoggerInterface;
use App\AuditLog\Enum\AuditSeverity;
use App\Certificate\Algorithm\SignatureAlgorithmInterface;
use App\Certificate\Algorithm\SignatureAlgorithmRegistry;
use App\Certificate\Entity\Certificate;
use App\Certificate\Repository\CertificateRepository;
use App\Core\Exception\DomainException;
use App\Core\Process\DriverException;
use App\Core\Process\JsonDriver;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * One CRL per suite's CA (ADR-016), signed in the CA token by bin/issue_cert.py
 * and kept as a file. Rebuilt on every revoke/hold/resume, and on read once it is
 * a day old - so a hold that simply runs out leaves the list within a day, and
 * nothing has to be scheduled. Valid for 7 days, so a verifier's copy never goes
 * stale before the next rebuild.
 */
final class CrlPublisher
{
    private const int NEXT_UPDATE_DAYS = 7;
    private const int REFRESH_AFTER_SECONDS = 86400;
    private const string KEY_LABEL = 'sign';

    private const array REASONS = [
        Certificate::REVOCATION_CESSATION_OF_OPERATION => 'cessation_of_operation',
    ];

    public function __construct(
        private readonly CertificateRepository $certificates,
        private readonly SignatureAlgorithmRegistry $algorithms,
        private readonly SuiteCredentials $credentials,
        private readonly JsonDriver $driver,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        #[Autowire(env: 'PKCS11_MODULE')]
        private readonly string $modulePath,
        #[Autowire(env: 'SIGIL_CA_PIN')]
        private readonly string $caPin,
        // Derived from the database, so one directory per test database (paratest).
        #[Autowire('%kernel.project_dir%/var/crl%env(default::TEST_TOKEN)%')]
        private readonly string $dir,
    ) {
    }

    private function path(SignatureAlgorithmInterface $suite): string
    {
        return sprintf('%s/crl-%s.crl', $this->dir, $suite->slug());
    }

    /**
     * The suite's current CRL (DER), rebuilt first when missing or a day old. A
     * failed rebuild falls back to the file while it is still inside its
     * nextUpdate, so a passing CA-token hiccup never stops signing.
     */
    public function current(SignatureAlgorithmInterface $suite): string
    {
        $path = $this->path($suite);
        clearstatcache(true, $path);
        $age = is_file($path) ? $this->clock->now()->getTimestamp() - (int) filemtime($path) : null;
        if (null === $age || $age > self::REFRESH_AFTER_SECONDS) {
            try {
                $this->publish($suite);
            } catch (\Throwable $e) {
                // An hour short of nextUpdate, so a verifier never gets an expired list from us.
                if (null === $age || $age > self::NEXT_UPDATE_DAYS * 86400 - 3600) {
                    throw $e;
                }
                $this->logger->warning('CRL rebuild failed; serving the previous one', ['exception' => $e, 'suite' => $suite->id()]);
            }
        }

        return (string) file_get_contents($path);
    }

    /**
     * Every provisioned suite's current CRL.
     *
     * @return list<string> DER
     */
    public function allCurrent(): array
    {
        $crls = [];
        foreach ($this->algorithms->all() as $suite) {
            if (is_file($this->credentials->caCertPath($suite))) {
                $crls[] = $this->current($suite);
            }
        }

        return $crls;
    }

    public function publish(SignatureAlgorithmInterface $suite): void
    {
        $caCertPath = $this->credentials->caCertPath($suite);
        if (!is_file($caCertPath)) {
            throw new DomainException(sprintf('The %s certificate authority is not initialized (run sigil:ca:init).', $suite->label()));
        }

        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $revoked = [];
        foreach ($this->certificates->findForRevocationList($suite->id(), $now) as $certificate) {
            $revokedAt = $certificate->getRevokedAt();
            $revoked[] = [
                'serial' => $certificate->getSerialNumber(),
                // A hold has no start date of its own; the row's last change is when it was placed.
                'revoked_at' => ($revokedAt ?? $certificate->getUpdatedAt() ?? $now)->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
                'reason' => null !== $revokedAt ? (self::REASONS[(string) $certificate->getRevocationReason()] ?? null) : 'certificate_hold',
            ];
        }

        try {
            /** @var array{crl_b64: string} $result */
            $result = $this->driver->run('issue_cert.py', [
                'mode' => 'crl',
                'module' => $this->modulePath,
                'signer' => [
                    'token_label' => $this->credentials->caTokenLabel($suite),
                    'key_label' => self::KEY_LABEL,
                    'pin' => $this->caPin,
                ],
                'issuer_cert_pem' => (string) file_get_contents($caCertPath),
                // Seconds since the epoch: increases with every rebuild, as RFC 5280 asks.
                'crl_number' => $now->getTimestamp(),
                'next_update_days' => self::NEXT_UPDATE_DAYS,
                'revoked' => $revoked,
            ], timeout: 60);
        } catch (DriverException $e) {
            throw new DomainException(sprintf('Could not sign the %s revocation list (%s).', $suite->label(), $e->error));
        }

        $path = $this->path($suite);
        if (!is_dir($this->dir) && !mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new DomainException('Could not create the CRL directory.');
        }
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp'; // two rebuilds at once must not share a file
        file_put_contents($tmp, base64_decode($result['crl_b64'], true));
        rename($tmp, $path);
    }

    /**
     * After a revoke, hold or resume. Never fails the change itself: the list is
     * rebuilt within a day anyway, so a failure here is audited, not raised.
     */
    public function republishFor(Certificate $certificate): void
    {
        try {
            $this->publish($this->algorithms->get($certificate->getAlgorithmId()));
        } catch (\Throwable $e) {
            $this->logger->error('CRL publish failed', ['exception' => $e]);
            $this->auditLogger->log(
                action: 'certificate.crl_publish_failed',
                payload: ['serialNumber' => $certificate->getSerialNumber(), 'error' => $e::class],
                subjectType: 'Certificate',
                subjectId: $certificate->getId()->toRfc4122(),
                severity: AuditSeverity::Warning,
            );
        }
    }
}
