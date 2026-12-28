<?php

declare(strict_types=1);

namespace App\Tests\Functional\Signing;

use App\AuditLog\AuditLoggerInterface;
use App\Certificate\Algorithm\EcdsaP384Sha384;
use App\Certificate\Algorithm\MlDsa65;
use App\Certificate\Algorithm\SignatureAlgorithmInterface;
use App\Certificate\Algorithm\SignatureAlgorithmRegistry;
use App\Certificate\Repository\CertificateRepository;
use App\Certificate\Service\CertificateIssuer;
use App\Certificate\Service\CrlPublisher;
use App\Certificate\Service\PinHasher;
use App\Certificate\Service\Pkcs11TokenManager;
use App\Certificate\Service\SuiteCredentials;
use App\Certificate\Service\TimestampAuthority;
use App\Core\Process\JsonDriver;
use App\Document\Enum\DocumentVersionKind;
use App\Document\Service\DocumentDownloader;
use App\Document\Service\DocumentUploader;
use App\Signing\Service\DocumentSigner;
use App\Signing\Exception\SigningException;
use App\Signing\Service\PadesSignRequest;
use App\Signing\Service\PadesSignerInterface;
use App\Tests\Functional\AuthWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The full signing chain end to end: upload → issue a real CA-signed cert in a
 * kryoptic token → sign the latest version with the real pyHanko/PKCS#11 driver
 * → assert a Signed DocumentVersion whose bytes are a valid PAdES that chains to
 * the Sigil CA. Requires an initialized CA (sigil:ca:init) and archive TSA
 * (sigil:tsa:init). Test env uses the "none" TSA, so there is no signature
 * timestamp (no network) - but the DSS and the ML-DSA archive timestamp are real.
 */
class DocumentSigningE2ETest extends AuthWebTestCase
{
    private const PIN = 'Test-PIN-2026!';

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

    public function testUploadIssueSignProducesAValidPadesSignedVersion(): void
    {
        $container = static::getContainer();
        $projectDir = (string) $container->getParameter('kernel.project_dir');
        $pdf = (string) file_get_contents($projectDir.'/tests/Fixtures/blank.pdf');

        $user = $this->createUser($this->uniqueEmail('e2e-sign'));
        $document = $container->get(DocumentUploader::class)->upload($user, $pdf, 'Agreement.pdf');

        $certificate = $container->get(CertificateIssuer::class)->issueForUser($user, self::PIN);
        $this->tokensToCleanUp[] = $certificate->getTokenLabel();

        $signedVersion = $container->get(DocumentSigner::class)->sign($document, $certificate, $user, self::PIN);

        // A second, Signed version exists; the original is preserved.
        self::assertSame(DocumentVersionKind::Signed, $signedVersion->getKind());
        self::assertSame(2, $signedVersion->getVersionNumber());
        self::assertCount(2, $document->getVersions());

        $signedBytes = $container->get(DocumentDownloader::class)->download($signedVersion, $user);
        self::assertStringStartsWith('%PDF', $signedBytes);
        // The signed copy carries a signature the original did not.
        self::assertGreaterThan(\strlen($pdf), \strlen($signedBytes));

        // It is a real PAdES signature that chains to the Sigil CA.
        self::assertSame('INTACT TRUSTED', $this->validatePades($signedBytes, $projectDir));
        // ADR-016: then the DSS (both suites' CRLs) and the ML-DSA archive timestamp over all of it.
        self::assertSame('TRUSTED mldsa65 ENTIRE_FILE CRLS=2', $this->validateArchiveTimestamp($signedBytes, $projectDir));
    }

    /**
     * Regression: signing an already-signed PDF must not collide with a field
     * the document already carries. The fixture holds a filled "Signature2"
     * field (the name our old version-numbered scheme produced), which used to
     * raise "Signature field ... appears to be filled already".
     */
    public function testSigningAnAlreadySignedPdfDoesNotCollideOnFieldName(): void
    {
        $container = static::getContainer();
        $projectDir = (string) $container->getParameter('kernel.project_dir');
        $pdf = (string) file_get_contents($projectDir.'/tests/Fixtures/signed-sig2.pdf');

        $user = $this->createUser($this->uniqueEmail('e2e-cosign'));
        $document = $container->get(DocumentUploader::class)->upload($user, $pdf, 'Countersign.pdf');

        $certificate = $container->get(CertificateIssuer::class)->issueForUser($user, self::PIN);
        $this->tokensToCleanUp[] = $certificate->getTokenLabel();

        $signedVersion = $container->get(DocumentSigner::class)->sign($document, $certificate, $user, self::PIN);

        self::assertSame(DocumentVersionKind::Signed, $signedVersion->getKind());
        $signedBytes = $container->get(DocumentDownloader::class)->download($signedVersion, $user);
        self::assertSame('INTACT TRUSTED', $this->validatePades($signedBytes, $projectDir));
    }

    /** The page size may sit on the parent /Pages node; stamp placement used to fail with a KeyError. */
    public function testAPdfWithAnInheritedPageSizeCanBeSigned(): void
    {
        $container = static::getContainer();
        $projectDir = (string) $container->getParameter('kernel.project_dir');
        $pdf = (string) file_get_contents($projectDir.'/tests/Fixtures/inherited-mediabox.pdf');

        $user = $this->createUser($this->uniqueEmail('e2e-mediabox'));
        $document = $container->get(DocumentUploader::class)->upload($user, $pdf, 'Inherited.pdf');

        $certificate = $container->get(CertificateIssuer::class)->issueForUser($user, self::PIN);
        $this->tokensToCleanUp[] = $certificate->getTokenLabel();

        $signedVersion = $container->get(DocumentSigner::class)->sign($document, $certificate, $user, self::PIN);

        $signedBytes = $container->get(DocumentDownloader::class)->download($signedVersion, $user);
        self::assertSame('INTACT TRUSTED', $this->validatePades($signedBytes, $projectDir));
    }

    public function testAHybridCrossReferencePdfCanBeSigned(): void
    {
        $container = static::getContainer();
        $projectDir = (string) $container->getParameter('kernel.project_dir');
        // Word, LibreOffice and most "print to PDF" paths emit these. pyHanko
        // refuses them in strict mode, which made every such upload fail with a
        // bare "Document signing failed" - see sign_pdf.py's writer.
        $pdf = (string) file_get_contents($projectDir.'/tests/Fixtures/hybrid-xref.pdf');

        $user = $this->createUser($this->uniqueEmail('e2e-hybrid'));
        $document = $container->get(DocumentUploader::class)->upload($user, $pdf, 'Exported from Word.pdf');

        $certificate = $container->get(CertificateIssuer::class)->issueForUser($user, self::PIN);
        $this->tokensToCleanUp[] = $certificate->getTokenLabel();

        $signedVersion = $container->get(DocumentSigner::class)->sign($document, $certificate, $user, self::PIN);

        self::assertSame(DocumentVersionKind::Signed, $signedVersion->getKind());
        $signedBytes = $container->get(DocumentDownloader::class)->download($signedVersion, $user);
        // A hybrid-reference file needs a non-strict reader on the way out too. The
        // signature covers its whole revision; the archive timestamp covers the rest.
        self::assertSame('INTACT TRUSTED ENTIRE_REVISION', $this->validatePades($signedBytes, $projectDir, strict: false));
        self::assertStringStartsWith('TRUSTED mldsa65 ENTIRE_FILE', $this->validateArchiveTimestamp($signedBytes, $projectDir, strict: false));
    }

    /**
     * ADR-014: the post-quantum suite end to end, root included - an ML-DSA-65
     * CA (provisioned here if the shared token volume lacks it, exactly as
     * sigil:ca:init would with that suite active), an RFC 9881 leaf under it,
     * a PAdES whose CMS signature is `mldsa65` in pure mode, validated by
     * pyHanko against that CA. Nothing in the chain is classical.
     */
    public function testTheMlDsaSuiteSignsAndValidatesEndToEnd(): void
    {
        $container = static::getContainer();
        $projectDir = (string) $container->getParameter('kernel.project_dir');
        $pdf = (string) file_get_contents($projectDir.'/tests/Fixtures/blank.pdf');

        $issuer = $this->issuerWithActive(new MlDsa65());
        if (!$issuer->hasCa()) {
            $issuer->bootstrapCa();
        }
        $caFile = (new SuiteCredentials($projectDir.'/var/ca'))->caCertPath(new MlDsa65());
        self::assertStringEndsWith('/ca-ml-dsa-65.crt', $caFile, 'a suite of its own gets a CA of its own');

        $user = $this->createUser($this->uniqueEmail('e2e-mldsa'));
        $document = $container->get(DocumentUploader::class)->upload($user, $pdf, 'Quantum-safe.pdf');

        $certificate = $issuer->issueForUser($user, self::PIN);
        $this->tokensToCleanUp[] = $certificate->getTokenLabel();
        self::assertSame(MlDsa65::ID, $certificate->getAlgorithmId());

        $signedVersion = $container->get(DocumentSigner::class)->sign($document, $certificate, $user, self::PIN);

        $signedBytes = $container->get(DocumentDownloader::class)->download($signedVersion, $user);
        self::assertSame('INTACT TRUSTED mldsa65', $this->validatePades($signedBytes, $projectDir, withAlgorithm: true, caFile: $caFile));
        // The classical CA must not vouch for it: the chains are separate on purpose.
        self::assertStringContainsString('UNTRUSTED', $this->validatePades($signedBytes, $projectDir, withAlgorithm: true));
        self::assertStringStartsWith('TRUSTED mldsa65 ENTIRE_FILE', $this->validateArchiveTimestamp($signedBytes, $projectDir));
    }

    /** ADR-016: a classical TSA that does not answer fails the whole signing, with a message that says so. */
    public function testAnUnreachableTimestampServiceSignsNothingAndSaysSo(): void
    {
        $container = static::getContainer();
        $projectDir = (string) $container->getParameter('kernel.project_dir');
        $user = $this->createUser($this->uniqueEmail('e2e-tsa-down'));
        $certificate = $container->get(CertificateIssuer::class)->issueForUser($user, self::PIN);
        $this->tokensToCleanUp[] = $certificate->getTokenLabel();

        $request = new PadesSignRequest(
            pdfBytes: (string) file_get_contents($projectDir.'/tests/Fixtures/blank.pdf'),
            tokenLabel: $certificate->getTokenLabel(),
            keyLabel: $certificate->getKeyLabel(),
            signingCertPem: $certificate->getCertificatePem(),
            caChainPem: (string) file_get_contents($projectDir.'/var/ca/ca.crt'),
            signerName: 'NOBODY',
            algorithmId: $certificate->getAlgorithmId(),
            tsaUrl: 'http://127.0.0.1:9/', // discard port: nothing listens
        );

        try {
            $container->get(PadesSignerInterface::class)->sign($request, self::PIN);
            self::fail('Signing without its timestamp must not succeed.');
        } catch (SigningException $e) {
            self::assertSame('The timestamp service did not respond. Nothing was signed. Please try again in a few minutes.', $e->getMessage());
        }
    }

    /** A CertificateIssuer whose active suite is $active, everything else from the container. */
    private function issuerWithActive(SignatureAlgorithmInterface $active): CertificateIssuer
    {
        $c = static::getContainer();
        $projectDir = (string) $c->getParameter('kernel.project_dir');

        return new CertificateIssuer(
            $c->get(Pkcs11TokenManager::class),
            new SignatureAlgorithmRegistry([new EcdsaP384Sha384(), new MlDsa65()], $active->id()),
            $c->get(CertificateRepository::class),
            $c->get(EntityManagerInterface::class),
            $c->get(AuditLoggerInterface::class),
            $c->get(ClockInterface::class),
            (string) getenv('PKCS11_MODULE'),
            (string) ($_ENV['SIGIL_CA_PIN'] ?? $_SERVER['SIGIL_CA_PIN']),
            (string) ($_ENV['SIGIL_SEAL_PIN'] ?? $_SERVER['SIGIL_SEAL_PIN']),
            new JsonDriver($projectDir.'/bin'),
            new SuiteCredentials($projectDir.'/var/ca'),
            $c->get(PinHasher::class),
            $c->get(CrlPublisher::class),
            $c->get(TimestampAuthority::class),
            $c->get(UrlGeneratorInterface::class),
            (string) ($_ENV['SIGIL_TSA_PIN'] ?? $_SERVER['SIGIL_TSA_PIN']),
        );
    }

    /**
     * Validates the last embedded signature with pyHanko against var/ca/ca.crt.
     *
     * $strict mirrors pyHanko's own default: it refuses to validate signatures in
     * hybrid-reference files, so that one case has to opt out.
     */
    private function validatePades(string $pdfBytes, string $projectDir, bool $strict = true, bool $withAlgorithm = false, ?string $caFile = null): string
    {
        $pdfFile = (string) tempnam(sys_get_temp_dir(), 'sigil-signed-');
        file_put_contents($pdfFile, $pdfBytes);

        $script = <<<'PY'
            import sys
            from pyhanko.keys import load_cert_from_pemder
            from pyhanko.pdf_utils.reader import PdfFileReader
            from pyhanko.sign.validation import validate_pdf_signature
            from pyhanko_certvalidator import ValidationContext
            ca = load_cert_from_pemder(sys.argv[2])
            vc = ValidationContext(trust_roots=[ca])
            with open(sys.argv[1], "rb") as fh:
                sig = PdfFileReader(fh, strict=sys.argv[3] == "1").embedded_regular_signatures[-1]
                st = validate_pdf_signature(sig, vc)
            out = [("INTACT" if st.intact else "BROKEN"), ("TRUSTED" if st.trusted else "UNTRUSTED")]
            if sys.argv[3] != "1":
                out.append(st.coverage.name)
            if sys.argv[4] == "1":
                out.append(sig.signer_info["signature_algorithm"]["algorithm"].native)
            print(*out)
            PY;

        $process = new Process(
            ['python3', '-c', $script, $pdfFile, $caFile ?? $projectDir.'/var/ca/ca.crt', $strict ? '1' : '0', $withAlgorithm ? '1' : '0'],
            cwd: $projectDir,
        );
        $process->run();
        @unlink($pdfFile);

        return trim($process->getOutput());
    }

    /** The last document timestamp, against the ML-DSA CA: trust, algorithm, coverage, CRLs in the DSS. */
    private function validateArchiveTimestamp(string $pdfBytes, string $projectDir, bool $strict = true): string
    {
        $pdfFile = (string) tempnam(sys_get_temp_dir(), 'sigil-lta-');
        file_put_contents($pdfFile, $pdfBytes);

        $script = <<<'PY'
            import sys
            import pyhanko_certvalidator.asn1_types  # noqa: F401
            from pyhanko.keys import load_cert_from_pemder
            from pyhanko.pdf_utils.reader import PdfFileReader
            from pyhanko.sign.validation import validate_pdf_timestamp
            from pyhanko_certvalidator import ValidationContext
            with open(sys.argv[1], "rb") as fh:
                r = PdfFileReader(fh, strict=sys.argv[3] == "1")
                ts = r.embedded_timestamp_signatures[-1]
                st = validate_pdf_timestamp(ts, validation_context=ValidationContext(trust_roots=[load_cert_from_pemder(sys.argv[2])]))
                print("TRUSTED" if st.trusted else "UNTRUSTED", ts.signer_info["signature_algorithm"]["algorithm"].native,
                      st.coverage.name, "CRLS=%d" % len(r.root["/DSS"].get("/CRLs", [])))
            PY;

        $caFile = (new SuiteCredentials($projectDir.'/var/ca'))->caCertPath(new MlDsa65());
        $process = new Process(['python3', '-c', $script, $pdfFile, $caFile, $strict ? '1' : '0'], cwd: $projectDir);
        $process->run();
        @unlink($pdfFile);

        return trim($process->getOutput().$process->getErrorOutput());
    }
}
