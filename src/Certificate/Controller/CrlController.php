<?php

declare(strict_types=1);

namespace App\Certificate\Controller;

use App\Certificate\Algorithm\SignatureAlgorithmRegistry;
use App\Certificate\Service\CrlPublisher;
use App\Certificate\Service\SuiteCredentials;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The CRL distribution point named in every certificate Sigil issues (ADR-016).
 * Public by design: a CRL holds serial numbers and reasons only, and is signed by
 * the CA, so it can be neither read for secrets nor forged.
 */
final class CrlController extends AbstractController
{
    #[Route('/crl/{slug}.crl', name: 'app_crl', methods: ['GET'])]
    public function show(string $slug, SignatureAlgorithmRegistry $algorithms, SuiteCredentials $credentials, CrlPublisher $crl, LoggerInterface $logger): Response
    {
        foreach ($algorithms->all() as $suite) {
            if ($suite->slug() !== $slug || !is_file($credentials->caCertPath($suite))) {
                continue;
            }

            try {
                $der = $crl->current($suite);
            } catch (\Throwable $e) {
                $logger->error('CRL unavailable', ['exception' => $e]);

                throw new ServiceUnavailableHttpException(300);
            }

            return new Response($der, Response::HTTP_OK, [
                'Content-Type' => 'application/pkix-crl',
                // Rebuilt at most daily; a verifier may keep a copy for an hour.
                'Cache-Control' => 'public, max-age=3600',
            ]);
        }

        throw new NotFoundHttpException();
    }
}
