<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Token secreto do webhook por número (webhook_token) e a data em que passou a valer
 * (webhook_token_date). Os dois começam nulos: o número segue na URL antiga até ser
 * registrado de novo na 360dialog.
 */
class Version_1_5_2 extends AbstractMigration
{
    protected function isApplicable(Schema $schema): bool
    {
        try {
            $table   = $this->concatPrefix('dialog_hsm_numbers');
            $columns = $this->entityManager->getConnection()->fetchAllAssociative(
                "SHOW COLUMNS FROM `{$table}` WHERE Field IN ('webhook_token', 'webhook_token_date')"
            );

            return count($columns) < 2;
        } catch (\Throwable) {
            return false;
        }
    }

    protected function up(): void
    {
        $table = $this->concatPrefix('dialog_hsm_numbers');

        $this->addSql("ALTER TABLE `{$table}` ADD COLUMN IF NOT EXISTS `webhook_token` VARCHAR(64) NULL DEFAULT NULL");
        $this->addSql("ALTER TABLE `{$table}` ADD COLUMN IF NOT EXISTS `webhook_token_date` DATETIME NULL DEFAULT NULL");
    }
}
