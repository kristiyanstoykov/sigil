<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The storage backend "aws" is now "s3". Object names are unchanged, so the
 * objects must already be in the store the S3_* settings point at.
 */
final class Version20261228110000 extends AbstractMigration
{
    private const TABLES = ['document_version', 'delivery_receipt', 'account_closure_record', 'temp_download'];

    public function getDescription(): string
    {
        return 'Storage keys: backend id "aws" becomes "s3" (ADR-009).';
    }

    public function up(Schema $schema): void
    {
        $this->rename('aws', 's3');
    }

    public function down(Schema $schema): void
    {
        $this->rename('s3', 'aws');
    }

    private function rename(string $from, string $to): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(
                "UPDATE $table SET storage_key = :to || substr(storage_key, :length) WHERE storage_key LIKE :pattern",
                ['to' => $to.':', 'length' => \strlen($from) + 2, 'pattern' => $from.':%'],
                ['length' => \Doctrine\DBAL\ParameterType::INTEGER],
            );
        }
    }
}
