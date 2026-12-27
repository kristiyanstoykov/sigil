<?php

declare(strict_types=1);

namespace App\Certificate\Service;

use App\Certificate\Algorithm\MlDsa65;
use App\Certificate\Algorithm\SignatureAlgorithmRegistry;
use App\Core\Exception\DomainException;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Sigil's archive TSA (ADR-016): an ML-DSA-65 key in its own token, certified by
 * the ML-DSA CA, that signs the document timestamp of every B-LTA signature in
 * whichever suite. One token per key generation, labelled with the day it was
 * issued (`sigil-tsa-YYYYMMDD`), so the label alone says when the key's use ends.
 * Provisioning and rotation are CertificateIssuer::bootstrapTsa().
 */
final class TimestampAuthority
{
    public const string TOKEN_PREFIX = 'sigil-tsa-';
    public const string KEY_LABEL = 'sign';
    /** Certificate validity, capped at the CA's own expiry (Evrotrust's 5/3 split). */
    public const int CERT_DAYS = 1825;
    /** How long the key signs timestamps; the certificate outlives it so the last ones stay verifiable. */
    public const int KEY_USE_YEARS = 3;
    /** sigil:tsa:init rotates this long before the end, so the start-up run always gets a chance. */
    public const int ROTATE_EARLY_DAYS = 30;
    // shortcut: 99999 is not a registered enterprise number (same arc as the dev TSA); register a PEN before any real deployment.
    public const string POLICY_OID = '1.3.6.1.4.1.99999.1.2';

    public function __construct(
        private readonly Pkcs11TokenManager $tokens,
        private readonly SuiteCredentials $credentials,
        private readonly SignatureAlgorithmRegistry $algorithms,
        private readonly ClockInterface $clock,
        #[Autowire(env: 'SIGIL_TSA_PIN')]
        private readonly string $pin,
    ) {
    }

    /** The newest TSA token, or null when none is provisioned. */
    public function currentLabel(): ?string
    {
        $labels = array_values(array_filter(
            $this->tokens->tokenLabels(),
            static fn (string $label): bool => str_starts_with($label, self::TOKEN_PREFIX),
        ));
        sort($labels);

        return $labels[\count($labels) - 1] ?? null;
    }

    /** Whether the key behind $label has reached the end of its use period, or will within $withinDays. */
    public function isDue(string $label, int $withinDays = 0): bool
    {
        $issued = \DateTimeImmutable::createFromFormat('!Ymd', substr($label, \strlen(self::TOKEN_PREFIX)), new \DateTimeZone('UTC'));
        if (false === $issued) {
            return true;
        }

        return $issued->modify(sprintf('+%d years', self::KEY_USE_YEARS)) <= $this->clock->now()->modify(sprintf('+%d days', $withinDays));
    }

    /**
     * What the signing driver needs to stamp with the current key.
     *
     * @return array{token_label: string, key_label: string, pin: string, cert_pem: string, chain_pem: string, policy: string}
     */
    public function driverCredentials(): array
    {
        $label = $this->currentLabel();
        if (null === $label || $this->isDue($label)) {
            throw new DomainException('The archive timestamp authority is not provisioned or is due for rotation (run sigil:tsa:init).');
        }

        // var/ is wiped on recreate; the certificate is also kept in the token.
        $certPath = $this->credentials->tsaCertPath($label);
        if (!is_file($certPath)) {
            $der = $this->tokens->readCertificate($label, self::KEY_LABEL);
            $tmp = $certPath.'.'.bin2hex(random_bytes(4)).'.tmp'; // a concurrent signing must not read half a PEM
            file_put_contents($tmp, "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n");
            rename($tmp, $certPath);
        }

        return [
            'token_label' => $label,
            'key_label' => self::KEY_LABEL,
            'pin' => $this->pin,
            'cert_pem' => (string) file_get_contents($certPath),
            'chain_pem' => (string) file_get_contents($this->credentials->caCertPath($this->algorithms->get(MlDsa65::ID))),
            'policy' => self::POLICY_OID,
        ];
    }
}
