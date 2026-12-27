<?php

declare(strict_types=1);

namespace App\Signing\Service;

/**
 * The "no timestamp" backend - no signature timestamp (the DSS and the ML-DSA archive timestamp are still added, ADR-016). Selectable via
 * SIGIL_TSA_ACTIVE_BACKEND=none (e.g. offline dev, or when no TSA is reachable).
 */
final class NoTsaProvider implements TsaProviderInterface
{
    public function label(): string
    {
        return 'None';
    }

    public function id(): string
    {
        return 'none';
    }

    public function url(): ?string
    {
        return null;
    }
}
