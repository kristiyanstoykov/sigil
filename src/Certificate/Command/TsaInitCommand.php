<?php

declare(strict_types=1);

namespace App\Certificate\Command;

use App\Certificate\Service\CertificateIssuer;
use App\Core\Exception\DomainException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'sigil:tsa:init',
    description: 'Provision or rotate the ML-DSA archive TSA key (B-LTA document timestamps, ADR-016); idempotent',
)]
final class TsaInitCommand extends Command
{
    public function __construct(private readonly CertificateIssuer $issuer)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $label = $this->issuer->bootstrapTsa();
        } catch (DomainException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        null === $label
            ? $io->note('Archive TSA key is current; nothing to do.')
            : $io->success(sprintf('Archive TSA key provisioned in token %s. Older TSA keys were destroyed.', $label));

        return Command::SUCCESS;
    }
}
