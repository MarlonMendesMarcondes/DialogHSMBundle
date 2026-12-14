<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Diz quais contatos estão com "Não contatar" (DNC) no canal WhatsApp.
 *
 * O canal 'whatsapp' é registrado pelo ChannelSubscriber com LeadModel::CHANNEL_FEATURE: o
 * contato pode marcá-lo na central de preferências e o usuário na ficha do contato. O core só
 * respeita o DNC nos canais dele (email/SMS) — envio de WhatsApp precisa checar aqui.
 *
 * Motivo 0 (DoNotContact::IS_CONTACTABLE) não bloqueia, como em DoNotContact::isContactable().
 */
class WhatsAppDncChecker
{
    public const CHANNEL = 'whatsapp';

    public const DISCARD_REASON = 'Contato com DNC no WhatsApp — envio descartado';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param array<int|string> $leadIds
     *
     * @return array<int, true> ids dos contatos com DNC no WhatsApp
     */
    public function findDncLeadIds(array $leadIds): array
    {
        $leadIds = array_values(array_unique(array_filter(array_map('intval', $leadIds))));

        if ([] === $leadIds) {
            return [];
        }

        $prefix = defined('MAUTIC_TABLE_PREFIX') ? MAUTIC_TABLE_PREFIX : '';

        $ids = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT lead_id FROM '.$prefix.'lead_donotcontact
             WHERE channel = :channel AND reason <> 0 AND lead_id IN (:ids)',
            ['channel' => self::CHANNEL, 'ids' => $leadIds],
            ['ids' => ArrayParameterType::INTEGER]
        );

        return array_fill_keys(array_map('intval', $ids), true);
    }

    public function isDnc(int $leadId): bool
    {
        return isset($this->findDncLeadIds([$leadId])[$leadId]);
    }
}
