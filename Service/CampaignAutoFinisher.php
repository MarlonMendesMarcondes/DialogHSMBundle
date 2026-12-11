<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Model\CampaignModel;
use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\DialogHSMBundle\Entity\MessageLog;
use MauticPlugin\DialogHSMBundle\EventListener\CampaignSubscriber;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Opção "Desativar a campanha ao terminar o envio" da ação de envio com fila (v2).
 *
 * Desativa a campanha publicada quando o disparo acabou, para o envio sair inteiro sem um
 * término programado que descarta o que ainda está na fila. Terminado quer dizer, tudo junto:
 *  - a ação marcada não tem nenhum passo depois dela (decisões de entregue/lido/respondeu
 *    parariam junto com a campanha);
 *  - a campanha já enviou algo e não tem mensagem "queued" (bulk, batch ou lotes programados);
 *  - o Mautic não tem contato esperando a entrada na campanha nem evento agendado;
 *  - nada aconteceu na campanha (envio ou evento) nos últimos SETTLE_MINUTES: a fila zera entre
 *    dois ciclos do cron do trigger, e sem essa margem a campanha desligaria no meio do disparo.
 *
 * Sem estado próprio: tudo sai do banco a cada verificação.
 */
class CampaignAutoFinisher
{
    public const PROPERTY       = 'deactivate_when_done';
    public const SETTLE_MINUTES = 10;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private CampaignModel $campaignModel,
        private LoggerInterface $logger,
        private TranslatorInterface $translator,
        private ?NotificationModel $notificationModel = null,
    ) {
    }

    /**
     * @return int[] campanhas desativadas nesta verificação
     */
    public function run(): array
    {
        $deactivated = [];

        foreach ($this->candidates() as $campaignId => $eventIds) {
            try {
                if ($this->isFinished($campaignId, $eventIds) && $this->deactivate($campaignId)) {
                    $deactivated[] = $campaignId;
                }
            } catch (\Throwable $e) {
                $this->logger->error('DialogHSM: falha ao verificar o fim do envio da campanha', [
                    'campaign_id' => $campaignId,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return $deactivated;
    }

    /**
     * Campanhas publicadas com a opção ligada em alguma ação de envio com fila.
     *
     * @return array<int, int[]> campaign_id => ids das ações marcadas
     */
    private function candidates(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT e.id, e.campaign_id, e.properties
             FROM '.$this->table('campaign_events').' e
             JOIN '.$this->table('campaigns').' c ON c.id = e.campaign_id
             WHERE e.type = :type AND e.deleted IS NULL AND c.is_published = 1 AND c.deleted IS NULL
               AND e.properties LIKE :flag',
            [
                'type' => CampaignSubscriber::ACTION_SEND_QUEUE,
                'flag' => '%'.self::PROPERTY.'%',
            ]
        );

        $candidates = [];

        foreach ($rows as $row) {
            $properties = @unserialize((string) $row['properties'], ['allowed_classes' => false]);

            if (is_array($properties) && !empty($properties[self::PROPERTY])) {
                $candidates[(int) $row['campaign_id']][] = (int) $row['id'];
            }
        }

        return $candidates;
    }

    /**
     * @param int[] $eventIds
     */
    public function isFinished(int $campaignId, array $eventIds): bool
    {
        $conn = $this->connection();

        // Passo depois da ação marcada: a opção não vale (o formulário avisa)
        if (false !== $conn->fetchOne(
            'SELECT 1 FROM '.$this->table('campaign_events').' WHERE parent_id IN (:ids) AND deleted IS NULL LIMIT 1',
            ['ids' => $eventIds],
            ['ids' => ArrayParameterType::INTEGER]
        )) {
            return false;
        }

        $logTable = $this->table('dialog_hsm_message_log');

        // Ainda não enviou nada: campanha recém-publicada, segmento ainda não montado
        if (false === $conn->fetchOne("SELECT 1 FROM {$logTable} WHERE campaign_id = ? LIMIT 1", [$campaignId])) {
            return false;
        }

        if (false !== $conn->fetchOne(
            "SELECT 1 FROM {$logTable} WHERE campaign_id = ? AND status = ? LIMIT 1",
            [$campaignId, MessageLog::STATUS_QUEUED]
        )) {
            return false;
        }

        $eventLog = $this->table('campaign_lead_event_log');

        if (false !== $conn->fetchOne("SELECT 1 FROM {$eventLog} WHERE campaign_id = ? AND is_scheduled = 1 LIMIT 1", [$campaignId])) {
            return false;
        }

        // Contato na campanha sem nenhum evento ainda: o trigger não chegou nele
        if (false !== $conn->fetchOne(
            'SELECT 1 FROM '.$this->table('campaign_leads')." cl
             WHERE cl.campaign_id = ? AND cl.manually_removed = 0
               AND NOT EXISTS (
                   SELECT 1 FROM {$eventLog} l
                   WHERE l.lead_id = cl.lead_id AND l.campaign_id = cl.campaign_id AND l.rotation = cl.rotation
               )
             LIMIT 1",
            [$campaignId]
        )) {
            return false;
        }

        $since = (new \DateTimeImmutable('-'.self::SETTLE_MINUTES.' minutes', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $recentSend  = $conn->fetchOne("SELECT 1 FROM {$logTable} WHERE campaign_id = ? AND date_sent > ? LIMIT 1", [$campaignId, $since]);
        $recentEvent = $conn->fetchOne("SELECT 1 FROM {$eventLog} WHERE campaign_id = ? AND date_triggered > ? LIMIT 1", [$campaignId, $since]);

        return false === $recentSend && false === $recentEvent;
    }

    private function deactivate(int $campaignId): bool
    {
        $campaign = $this->campaignModel->getEntity($campaignId);

        if (null === $campaign || !$campaign->isPublished()) {
            return false;
        }

        $campaign->setIsPublished(false);
        $this->campaignModel->saveEntity($campaign);

        $sent = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM '.$this->table('dialog_hsm_message_log').' WHERE campaign_id = ? AND status IN (?)',
            [$campaignId, [MessageLog::STATUS_SENT, MessageLog::STATUS_DELIVERED, MessageLog::STATUS_READ, MessageLog::STATUS_PENDING_WEBHOOK]],
            [ParameterType::INTEGER, ArrayParameterType::STRING]
        );

        $this->logger->notice('DialogHSM: campanha desativada ao terminar o envio', [
            'campaign_id' => $campaignId,
            'sent'        => $sent,
        ]);

        $this->notifyOwner($campaign->getCreatedBy(), $campaign->getName(), $campaignId, $sent);

        return true;
    }

    private function notifyOwner(mixed $createdBy, ?string $name, int $campaignId, int $sent): void
    {
        if (null === $this->notificationModel) {
            return;
        }

        try {
            $userId = $createdBy instanceof User ? $createdBy->getId() : (int) $createdBy;
            $user   = $userId > 0 ? $this->entityManager->find(User::class, $userId) : null;

            if (null === $user) {
                return;
            }

            $this->notificationModel->addNotification(
                $this->translator->trans('dialoghsm.campaign.deactivate_when_done.notification', [
                    '%name%' => (string) $name,
                    '%id%'   => $campaignId,
                    '%sent%' => $sent,
                ]),
                'campaign',
                false,
                $this->translator->trans('dialoghsm.campaign.deactivate_when_done.notification.header'),
                'ri-whatsapp-line',
                null,
                $user
            );
        } catch (\Throwable $e) {
            $this->logger->warning('DialogHSM: falha ao notificar o fim do envio da campanha', [
                'campaign_id' => $campaignId,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    private function table(string $name): string
    {
        return (defined('MAUTIC_TABLE_PREFIX') ? MAUTIC_TABLE_PREFIX : '').$name;
    }
}
