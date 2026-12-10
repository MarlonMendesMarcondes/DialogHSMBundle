<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * "Descartada" (dlq) passou a ser só o envio que o plugin decidiu não fazer (campanha desativada
 * além do prazo ou removida); tentativa esgotada por erro da 360dialog passou a ser falha.
 *
 * A ordem importa: primeiro os dlq antigos (tentativas esgotadas) viram failed, depois os
 * descartes gravados como failed viram dlq, sem o prefixo "[API 360dialog]" (a API nem foi
 * chamada). Os dois filtros deixam de fora o descarte já gravado como dlq, para a migration não
 * voltar a valer depois de aplicada: o motor reavalia todas a cada atualização do plugin.
 */
class Version_1_5_1 extends AbstractMigration
{
    private const DISCARDED = "`status` = 'failed' AND (`error_message` LIKE '[API 360dialog] Campanha desativada há mais de %' OR `error_message` = '[API 360dialog] Campanha removida')";

    private const RETRIES_EXHAUSTED = "`status` = 'dlq' AND NOT (IFNULL(`error_message`, '') LIKE 'Campanha desativada há mais de %' OR IFNULL(`error_message`, '') = 'Campanha removida')";

    protected function isApplicable(Schema $schema): bool
    {
        try {
            $table = $this->concatPrefix('dialog_hsm_message_log');

            return false !== $this->entityManager->getConnection()->fetchOne(
                'SELECT 1 FROM `'.$table.'` WHERE ('.self::RETRIES_EXHAUSTED.') OR ('.self::DISCARDED.') LIMIT 1'
            );
        } catch (\Throwable) {
            return false;
        }
    }

    protected function up(): void
    {
        $table = $this->concatPrefix('dialog_hsm_message_log');

        $this->addSql("UPDATE `{$table}` SET `status` = 'failed' WHERE ".self::RETRIES_EXHAUSTED);

        $this->addSql("
            UPDATE `{$table}`
            SET `status` = 'dlq',
                `error_message` = SUBSTRING(`error_message`, CHAR_LENGTH('[API 360dialog] ') + 1)
            WHERE ".self::DISCARDED
        );
    }
}
