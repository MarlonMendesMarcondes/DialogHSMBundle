<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Controller;

use Mautic\CoreBundle\Controller\FormController;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use MauticPlugin\DialogHSMBundle\Entity\MessageLog;
use MauticPlugin\DialogHSMBundle\Entity\MessageLogRepository;
use MauticPlugin\DialogHSMBundle\Integration\DialogHSMIntegration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\Attribute\Required;

class MessageLogController extends FormController
{
    private const DEFAULT_MAX_LOGS  = 100_000;
    private const PAGE_LIMIT        = 50;
    private const DASHBOARD_CACHE_TTL = 60;

    private const FILTER_KEYS = ['status', 'dateFrom', 'dateTo', 'senderName', 'contact', 'templateName'];

    private IntegrationsHelper $integrationsHelper;
    private CacheInterface $cache;

    #[Required]
    public function setIntegrationsHelper(IntegrationsHelper $integrationsHelper): void
    {
        $this->integrationsHelper = $integrationsHelper;
    }

    #[Required]
    public function setCache(CacheInterface $cache): void
    {
        $this->cache = $cache;
    }

    /**
     * Logs e painel são de quem opera números ou mensagens; limpar a fila cancela envios já
     * programados, então fica com quem pode apagar números.
     */
    private const PERM_VIEW  = ['dialoghsm:numbers:view', 'dialoghsm:whatsappmessages:view'];
    private const PERM_PURGE = ['dialoghsm:numbers:delete'];

    protected function isGrantedAny(string ...$permissions): bool
    {
        return (bool) $this->security?->isGranted($permissions, 'MATCH_ONE');
    }

    private function getMaxLogs(): int
    {
        try {
            $integration = $this->integrationsHelper->getIntegration(DialogHSMIntegration::NAME);
            $apiKeys     = $integration->getIntegrationConfiguration()->getApiKeys() ?? [];
            $raw         = (int) ($apiKeys['log_max_records'] ?? self::DEFAULT_MAX_LOGS);

            if ($raw <= 0) {
                return 0; // 0 = sem limite (limpeza desabilitada), mesma convenção de SendWhatsAppMessageHandler e MessageLogRepository::prune()
            }

            return max(1_000, min(1_000_000, $raw));
        } catch (\Throwable) {
            return self::DEFAULT_MAX_LOGS;
        }
    }

    public function dashboardAction(Request $request, MessageLogRepository $messageLogRepository): Response
    {
        if (!$this->isGrantedAny(...self::PERM_VIEW)) {
            return $this->accessDenied();
        }

        $allowedDays = [7, 14, 30];
        $chartDays   = in_array((int) $request->query->get('days', 7), $allowedDays, true)
            ? (int) $request->query->get('days', 7)
            : 7;

        $timezone = $this->coreParametersHelper->get('default_timezone', 'UTC');
        $now      = new \DateTime('now', new \DateTimeZone($timezone));
        // date_sent é gravado em UTC: os limites vão em UTC (meia-noite local de 7 dias atrás
        // convertida). Formatados no fuso do Mautic, o card "24h" cobria 27h em BRT.
        $utc      = new \DateTimeZone('UTC');
        $from24h  = (clone $now)->modify('-24 hours')->setTimezone($utc);
        $from7d   = (clone $now)->modify('-7 days')->setTime(0, 0, 0)->setTimezone($utc);

        // Chave inclui hora atual para que o cache expire organicamente a cada 60s
        // e o slot horário garante que não haja stale excessivo entre janelas.
        $hourSlot = $now->format('YmdH');

        $dashboardData = $this->cache->get(
            "dialoghsm.dashboard.all.{$chartDays}.{$hourSlot}",
            function (ItemInterface $item) use ($messageLogRepository, $from24h, $from7d, $chartDays, $timezone): array {
                $item->expiresAfter(self::DASHBOARD_CACHE_TTL);

                return [
                    'stats24h'    => $messageLogRepository->getStatsByPeriod($from24h),
                    'stats7d'     => $messageLogRepository->getStatsByPeriod($from7d),
                    'chartRaw'    => $messageLogRepository->getChartData($chartDays, $timezone),
                    'dispatches'  => $messageLogRepository->getGroupedDispatches(byDate: false),
                    'dispatchesByDate' => $messageLogRepository->getGroupedDispatches(byDate: true),
                    'replied24h'  => $messageLogRepository->countReplied($from24h),
                    'replied7d'   => $messageLogRepository->countReplied($from7d),
                ];
            }
        );

        $stats24h   = $dashboardData['stats24h'];
        $stats7d    = $dashboardData['stats7d'];
        $chartRaw   = $dashboardData['chartRaw'];
        $dispatches = $dashboardData['dispatches'];
        // Entrada de cache gravada antes desta chave existir não a tem (expira em DASHBOARD_CACHE_TTL).
        $dispatchesByDate = $dashboardData['dispatchesByDate'] ?? [];
        $replied24h = $dashboardData['replied24h'];
        $replied7d  = $dashboardData['replied7d'];

        // Prepara dados para Chart.js
        $labels   = array_keys($chartRaw);
        $statuses = ['queued', 'pending_webhook', 'sent', 'delivered', 'read', 'replied', 'failed', 'dlq', 'invalid'];
        $datasets = [];
        $colors   = [
            'queued'    => 'rgba(150, 150, 150, 0.85)',
            'pending_webhook' => 'rgba(176, 128, 32, 0.85)',
            'sent'      => 'rgba(92, 184, 92, 0.85)',
            'delivered' => 'rgba(23, 162, 184, 0.85)',
            'read'      => 'rgba(2, 117, 216, 0.85)',
            'replied'   => 'rgba(111, 66, 193, 0.85)',
            'failed'    => 'rgba(217, 83, 79, 0.85)',
            'dlq'       => 'rgba(240, 173, 78, 0.85)',
            'invalid'   => 'rgba(169, 68, 66, 0.85)',
        ];

        foreach ($statuses as $status) {
            $datasets[] = [
                'label'           => $status,
                'backgroundColor' => $colors[$status],
                'data'            => array_values(array_map(fn ($day) => $day[$status], $chartRaw)),
            ];
        }

        return $this->delegateView([
            'viewParameters'  => [
                'stats24h'    => $stats24h,
                'stats7d'     => $stats7d,
                'replied24h'  => $replied24h,
                'replied7d'   => $replied7d,
                'chartJson'   => json_encode(['labels' => $labels, 'datasets' => $datasets]),
                'chartDays'   => $chartDays,
                'timezone'    => $this->coreParametersHelper->get('default_timezone', 'UTC'),
                'dispatches'  => $dispatches,
                'dispatchesByDate' => $dispatchesByDate,
                'tmpl'        => 'index',
            ],
            'contentTemplate' => '@DialogHSM/MessageLog/dashboard.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_dialoghsm_dashboard',
                'mauticContent' => 'dialoghsm_dashboard',
                'route'         => $this->generateUrl('mautic_dialoghsm_dashboard'),
            ],
        ]);
    }

    public function indexAction(Request $request, MessageLogRepository $messageLogRepository, int $page = 1): Response
    {
        if (!$this->isGrantedAny(...self::PERM_VIEW)) {
            return $this->accessDenied();
        }

        $session = $request->getSession();

        // --- Filtros ---
        if ($request->isMethod('POST') && $request->request->has('dialoghsm_log_filter')) {
            $filters = $this->extractFilters($request->request->all('dialoghsm_log_filter'));
            $session->set('mautic.dialoghsm.log.filters', $filters);
            // Volta para a página 1 ao aplicar filtro
            $page = 1;
        } elseif ($request->query->has('clearFilters')) {
            $session->remove('mautic.dialoghsm.log.filters');
            $page = 1;

            return $this->redirect($this->generateUrl('mautic_dialoghsm_log_index', ['page' => 1]));
        }

        $filters = $session->get('mautic.dialoghsm.log.filters', []);

        if ($request->query->has('limit')) {
            $limit = max(1, min(100, (int) $request->query->get('limit')));
            $session->set('mautic.dialoghsm.log.limit', $limit);
            $page = 1;
        } else {
            $limit = $session->get('mautic.dialoghsm.log.limit', self::PAGE_LIMIT);
        }
        $start   = (1 === $page) ? 0 : (($page - 1) * $limit);
        if ($start < 0) {
            $start = 0;
        }

        $total = $messageLogRepository->countAll($filters);
        $items = $messageLogRepository->getLogs($start, $limit, $filters);

        if ($total && $total < ($start + 1)) {
            $lastPage = (int) (ceil($total / $limit)) ?: 1;
            $session->set('mautic.dialoghsm.log.page', $lastPage);

            return $this->postActionRedirect([
                'returnUrl'       => $this->generateUrl('mautic_dialoghsm_log_index', ['page' => $lastPage]),
                'viewParameters'  => ['page' => $lastPage],
                'contentTemplate' => 'MauticPlugin\DialogHSMBundle\Controller\MessageLogController::indexAction',
                'passthroughVars' => [
                    'activeLink'    => '#mautic_dialoghsm_log_index',
                    'mauticContent' => 'dialoghsm_log',
                ],
            ]);
        }

        $session->set('mautic.dialoghsm.log.page', $page);

        return $this->delegateView([
            'viewParameters' => [
                'items'        => $items,
                'totalItems'   => $total,
                'maxLogs'      => $this->getMaxLogs(),
                'page'         => $page,
                'limit'        => $limit,
                'filters'      => $filters,
                'senderNames'   => $messageLogRepository->getDistinctSenderNames(),
                'templateNames' => $messageLogRepository->getDistinctTemplateNames(),
                'timezone'     => $this->coreParametersHelper->get('default_timezone', 'UTC'),
                'tmpl'         => $request->get('tmpl', 'index'),
            ],
            'contentTemplate' => '@DialogHSM/MessageLog/list.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_dialoghsm_log_index',
                'mauticContent' => 'dialoghsm_log',
                'route'         => $this->generateUrl('mautic_dialoghsm_log_index', ['page' => $page]),
            ],
        ]);
    }

    public function purgeQueuedAction(Request $request, MessageLogRepository $messageLogRepository): Response
    {
        if (!$this->isGrantedAny(...self::PERM_PURGE)) {
            return $this->accessDenied();
        }

        if ($request->isMethod('POST')) {
            $token = (string) $request->request->get('_token', '');
            if (!$this->isCsrfTokenValid('dialoghsm_purge_queued', $token)) {
                throw $this->createAccessDeniedException();
            }

            $templateName = trim((string) $request->request->get('templateName', ''));
            $senderName   = trim((string) $request->request->get('senderName', ''));
            $campaignId   = (int) $request->request->get('campaignId', 0);

            $deleted = $messageLogRepository->deleteQueued(
                $templateName !== '' ? $templateName : null,
                $senderName !== '' ? $senderName : null,
                $campaignId > 0 ? $campaignId : null,
            );

            return $this->postActionRedirect([
                'returnUrl'       => $this->generateUrl('mautic_dialoghsm_log_index'),
                'contentTemplate' => 'MauticPlugin\DialogHSMBundle\Controller\MessageLogController::indexAction',
                'passthroughVars' => [
                    'activeLink'    => '#mautic_dialoghsm_log_index',
                    'mauticContent' => 'dialoghsm_log',
                ],
                'flashes' => [
                    [
                        'type'    => 'notice',
                        'msg'     => 'dialoghsm.log.purge.success',
                        'msgVars' => ['%count%' => $deleted],
                    ],
                ],
            ]);
        }

        $totalQueued = $messageLogRepository->countAll(['status' => MessageLog::STATUS_QUEUED]);

        return $this->delegateView([
            'viewParameters' => [
                'totalQueued'   => $totalQueued,
                'senderNames'   => $messageLogRepository->getDistinctSenderNames(),
                'templateNames' => $messageLogRepository->getDistinctTemplateNames(),
                'tmpl'          => 'index',
            ],
            'contentTemplate' => '@DialogHSM/MessageLog/purge_queued.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_dialoghsm_log_index',
                'mauticContent' => 'dialoghsm_purge_queued',
                'route'         => $this->generateUrl('mautic_dialoghsm_log_purge_queued'),
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, string>
     */
    private function extractFilters(array $raw): array
    {
        $filters = [];
        foreach (self::FILTER_KEYS as $key) {
            $value = trim((string) ($raw[$key] ?? ''));
            if ('' !== $value) {
                $filters[$key] = $value;
            }
        }

        return $filters;
    }
}
