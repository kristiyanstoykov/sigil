<?php

declare(strict_types=1);

namespace App\Signing\Service;

use App\AuditLog\AuditLoggerInterface;
use App\Certificate\Algorithm\SignatureAlgorithmRegistry;
use App\Certificate\Service\CrlPublisher;
use App\Certificate\Service\SuiteCredentials;
use App\Certificate\Service\TimestampAuthority;
use App\Core\Process\DriverException;
use App\Core\Process\JsonDriver;
use App\AuditLog\Enum\AuditSeverity;
use App\Signing\Exception\SigningException;
use App\Signing\Exception\TokenPinRejectedException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * {@see PadesSignerInterface} backed by bin/sign_pdf.py over native PKCS#11.
 * Mirrors {@see \App\Certificate\Service\CertificateIssuer::runDriver}: JSON on
 * stdin (PIN never on argv/disk), JSON on stdout, and on failure the driver
 * reports only the exception *type* - which we audit and then surface as a
 * generic message, so a PIN can never leak into a log or the UI.
 */
final class PyHankoAdapter implements PadesSignerInterface
{
    /**
     * python-pkcs11 error type names the driver reports when the TOKEN itself
     * rejected the PIN (CKR_PIN_INCORRECT / CKR_PIN_LOCKED). Reaching these
     * despite the hash gate means hash⇄token desync (ADR-008).
     */
    private const array TOKEN_PIN_REJECTIONS = ['PinIncorrect', 'PinLocked'];

    /**
     * Driver failures we can explain. The driver still never forwards exception
     * *messages* - those can echo input, including the PIN - so it reports a
     * stable code for the conditions it recognises, and this maps the code to
     * something the user can act on. Anything else stays generic.
     */
    private const array EXPLAINED = [
        'EncryptedPdf' => 'This PDF is password-protected, so it cannot be signed. Remove the password and upload it again.',
        'UnsupportedAlgorithm' => 'This certificate\'s signature suite is not supported by the signing driver.',
        'Timeout' => 'Signing timed out - most likely the timestamp authority did not answer. Nothing was signed; please try again.',
        'TimestampUnavailable' => self::TIMESTAMP_SERVICE_DOWN,
        'RevocationUnavailable' => self::TIMESTAMP_SERVICE_DOWN,
        'ArchiveTimestampFailed' => self::ARCHIVE_FAILED,
    ];

    private const string TIMESTAMP_SERVICE_DOWN = 'The timestamp service did not respond. Nothing was signed. Please try again in a few minutes.';
    private const string ARCHIVE_FAILED = 'Sigil could not complete the long-term timestamp. Nothing was signed.';

    public function __construct(
        private readonly AuditLoggerInterface $auditLogger,
        private readonly SignatureAlgorithmRegistry $algorithms,
        private readonly JsonDriver $driver,
        #[Autowire(env: 'PKCS11_MODULE')]
        private readonly string $modulePath,
        private readonly CrlPublisher $crl,
        private readonly TimestampAuthority $archiveTsa,
        private readonly SuiteCredentials $credentials,
        private readonly TsaProviderRegistry $tsa,
        #[Autowire(env: 'SIGIL_TSA_TRUST_ROOTS')]
        private readonly string $extraTrustRoots,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function sign(PadesSignRequest $request, #[\SensitiveParameter] string $pin): string
    {
        // B-LTA (ADR-016): our CRLs and the archive TSA key, or nothing is signed.
        try {
            $crls = array_map(base64_encode(...), $this->crl->allCurrent());
            $archiveTsa = $this->archiveTsa->driverCredentials();
        } catch (\Throwable $e) {
            $this->auditFailure($e::class);

            throw new SigningException(self::ARCHIVE_FAILED);
        }

        $result = $this->runDriver([
            'module' => $this->modulePath,
            'pdf_b64' => base64_encode($request->pdfBytes),
            'signer' => [
                'token_label' => $request->tokenLabel,
                'key_label' => $request->keyLabel,
                'signing_cert_pem' => $request->signingCertPem,
                'pin' => $pin,
            ],
            'ca_chain_pem' => $request->caChainPem,
            // The certificate's suite decides digest, CMS algorithm and how the
            // token is fed (prehash vs pure) - the driver dispatches on this.
            'algorithm' => $this->algorithms->get($request->algorithmId)->toDriverSpec(),
            'field_name' => $request->fieldName,
            'reason' => $request->reason,
            'location' => $request->location,
            'tsa_url' => $request->tsaUrl,
            'ltv' => [
                'trust_roots_pem' => $this->trustRootsPem(),
                'crls_b64' => $crls,
                // Only the classical TSA's chain needs fetching; ours is supplied above.
                'fetch' => null !== $request->tsaUrl,
                // Must match the URL CertificateIssuer writes into certificates.
                'own_crl_prefix' => \dirname($this->urls->generate('app_crl', ['slug' => 'any'], UrlGeneratorInterface::ABSOLUTE_URL)).'/',
            ],
            'archive_tsa' => $archiveTsa,
            'appearance' => array_filter([
                'signer_name' => $request->signerName,
                'line1' => $request->appearanceLine1,
            ], static fn (?string $value): bool => null !== $value),
            'page' => $request->page,
        ]);

        $pdf = base64_decode($result['pdf_b64'], true);
        if (false === $pdf || '' === $pdf) {
            throw new SigningException('Document signing failed.');
        }

        return $pdf;
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array{pdf_b64: string}
     */
    private function runDriver(#[\SensitiveParameter] array $request): array
    {
        try {
            /** @var array{pdf_b64: string} $response */
            $response = $this->driver->run('sign_pdf.py', $request, timeout: 120); // a TSA round-trip can be slow

            return $response;
        } catch (DriverException $e) {
            // A token PIN rejection is handled (and audited) by the caller via
            // the ADR-008 desync path; don't double-audit it as a signing fault.
            if (\in_array($e->error, self::TOKEN_PIN_REJECTIONS, true)) {
                throw new TokenPinRejectedException('The token rejected the PIN.');
            }

            $this->auditFailure($e->error);

            throw new SigningException(self::EXPLAINED[$e->error] ?? 'Document signing failed.');
        }
    }

    private function auditFailure(string $error): void
    {
        $this->auditLogger->log(
            action: 'document.signing_failed',
            payload: ['error' => $error, 'tsa' => $this->tsa->active()->label()],
            severity: AuditSeverity::Critical,
        );
    }

    /** Every provisioned suite's root (a document may carry both), plus a private TSA's if configured. */
    private function trustRootsPem(): string
    {
        $pem = '' !== $this->extraTrustRoots && is_file($this->extraTrustRoots) ? (string) file_get_contents($this->extraTrustRoots) : '';
        foreach ($this->algorithms->all() as $suite) {
            $path = $this->credentials->caCertPath($suite);
            if (is_file($path)) {
                $pem .= file_get_contents($path);
            }
        }

        return $pem;
    }
}
