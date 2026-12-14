<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Controller;

use Mautic\CoreBundle\Controller\FormController;
use MauticPlugin\DialogHSMBundle\Api\DialogHSMPartnerApi;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Model\WhatsAppNumberModel;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumberBalanceHistoryRepository;
use MauticPlugin\DialogHSMBundle\Service\BalanceAlertService;
use MauticPlugin\DialogHSMBundle\Service\BalanceHistoryRecorder;
use MauticPlugin\DialogHSMBundle\Service\MultiWebhookService;
use MauticPlugin\DialogHSMBundle\DTO\TemplateDefinition;
use MauticPlugin\DialogHSMBundle\Service\PartnerConfigProvider;
use MauticPlugin\DialogHSMBundle\Service\TemplateCategoryResolver;
use MauticPlugin\DialogHSMBundle\Service\WebhookRegistrar;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class WhatsAppNumberController extends FormController
{
    private MultiWebhookService $multiWebhookService;
    private DialogHSMPartnerApi $partnerApi;
    private PartnerConfigProvider $partnerConfigProvider;
    private BalanceAlertService $balanceAlertService;
    private BalanceHistoryRecorder $balanceHistoryRecorder;
    private WhatsAppNumberBalanceHistoryRepository $balanceHistoryRepository;
    private TemplateCategoryResolver $templateResolver;
    private WebhookRegistrar $webhookRegistrar;

    #[Required]
    public function setWebhookRegistrar(WebhookRegistrar $webhookRegistrar): void
    {
        $this->webhookRegistrar = $webhookRegistrar;
    }

    #[Required]
    public function setTemplateResolver(TemplateCategoryResolver $templateResolver): void
    {
        $this->templateResolver = $templateResolver;
    }

    #[Required]
    public function setMultiWebhookService(MultiWebhookService $service): void
    {
        $this->multiWebhookService = $service;
    }

    #[Required]
    public function setPartnerApi(DialogHSMPartnerApi $partnerApi): void
    {
        $this->partnerApi = $partnerApi;
    }

    #[Required]
    public function setPartnerConfigProvider(PartnerConfigProvider $partnerConfigProvider): void
    {
        $this->partnerConfigProvider = $partnerConfigProvider;
    }

    #[Required]
    public function setBalanceAlertService(BalanceAlertService $balanceAlertService): void
    {
        $this->balanceAlertService = $balanceAlertService;
    }

    #[Required]
    public function setBalanceHistoryRecorder(BalanceHistoryRecorder $balanceHistoryRecorder): void
    {
        $this->balanceHistoryRecorder = $balanceHistoryRecorder;
    }

    #[Required]
    public function setBalanceHistoryRepository(WhatsAppNumberBalanceHistoryRepository $repository): void
    {
        $this->balanceHistoryRepository = $repository;
    }

    /**
     * O número guarda a chave da API decifrada e o baseUrl para onde ela é enviada: toda ação
     * passa por aqui, inclusive as de JSON usadas pelo formulário.
     */
    protected function isGrantedAny(string ...$permissions): bool
    {
        return (bool) $this->security?->isGranted($permissions, 'MATCH_ONE');
    }

    /**
     * O core só valida o token CSRF (header X-CSRF-Token) em POST AJAX sob /s/. A tela sempre
     * faz estes POSTs por AJAX; um POST comum vindo de fora passaria sem token.
     */
    private function isNonAjaxPost(Request $request): bool
    {
        return Request::METHOD_POST === $request->getMethod() && !$request->isXmlHttpRequest();
    }

    private function jsonAccessDenied(): JsonResponse
    {
        return new JsonResponse(['error' => 'Access denied'], 403);
    }

    /**
     * @return JsonResponse|Response
     */
    public function indexAction(Request $request, int $page = 1)
    {
        if (!$this->isGrantedAny('dialoghsm:numbers:view')) {
            return $this->accessDenied();
        }

        $model = $this->getModel('dialoghsm.whatsappnumber');
        \assert($model instanceof WhatsAppNumberModel);

        $session = $request->getSession();

        $limit = $session->get('mautic.dialoghsm.number.limit', $this->coreParametersHelper->get('default_pagelimit'));
        $start = (1 === $page) ? 0 : (($page - 1) * $limit);
        if ($start < 0) {
            $start = 0;
        }

        $search = $request->get('search', $session->get('mautic.dialoghsm.number.filter', ''));
        $session->set('mautic.dialoghsm.number.filter', $search);

        $filter  = ['string' => $search];
        $orderBy    = $session->get('mautic.dialoghsm.number.orderby', 'wn.name');
        $orderByDir = $session->get('mautic.dialoghsm.number.orderbydir', 'ASC');

        $items = $model->getEntities([
            'start'      => $start,
            'limit'      => $limit,
            'filter'     => $filter,
            'orderBy'    => $orderBy,
            'orderByDir' => $orderByDir,
        ]);

        $count = count($items);
        if ($count && $count < ($start + 1)) {
            $lastPage = (floor($count / $limit)) ?: 1;
            $session->set('mautic.dialoghsm.number.page', $lastPage);
            $returnUrl = $this->generateUrl('mautic_dialoghsm_number_index', ['page' => $lastPage]);

            return $this->postActionRedirect([
                'returnUrl'       => $returnUrl,
                'viewParameters'  => ['page' => $lastPage],
                'contentTemplate' => 'MauticPlugin\DialogHSMBundle\Controller\WhatsAppNumberController::indexAction',
                'passthroughVars' => [
                    'activeLink'    => '#mautic_dialoghsm_number_index',
                    'mauticContent' => 'dialoghsm_number',
                ],
            ]);
        }

        $session->set('mautic.dialoghsm.number.page', $page);

        return $this->delegateView([
            'viewParameters' => [
                'searchValue' => $search,
                'items'       => $items,
                'totalItems'  => $count,
                'page'        => $page,
                'limit'       => $limit,
                'tmpl'        => $request->get('tmpl', 'index'),
            ],
            'contentTemplate' => '@DialogHSM/WhatsAppNumber/list.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_dialoghsm_number_index',
                'mauticContent' => 'dialoghsm_number',
                'route'         => $this->generateUrl('mautic_dialoghsm_number_index', ['page' => $page]),
            ],
        ]);
    }

    /**
     * @return Response
     */
    public function newAction(Request $request)
    {
        if (!$this->isGrantedAny('dialoghsm:numbers:create')) {
            return $this->accessDenied();
        }

        $model  = $this->getModel('dialoghsm.whatsappnumber');
        \assert($model instanceof WhatsAppNumberModel);
        $entity = $model->getEntity();

        $action = $this->generateUrl('mautic_dialoghsm_number_action', ['objectAction' => 'new']);
        $form   = $model->createForm($entity, $this->formFactory, $action);

        if ('POST' === $request->getMethod()) {
            $valid = false;
            if (!$cancelled = $this->isFormCancelled($form)) {
                if ($valid = $this->isFormValid($form)) {
                    $model->saveEntity($entity);

                    $this->addFlashMessage(
                        'mautic.core.notice.created',
                        [
                            '%name%'      => $entity->getName(),
                            '%menu_link%' => 'mautic_dialoghsm_number_index',
                            '%url%'       => $this->generateUrl(
                                'mautic_dialoghsm_number_action',
                                ['objectAction' => 'edit', 'objectId' => $entity->getId()]
                            ),
                        ]
                    );

                    if ($this->getFormButton($form, ['buttons', 'save'])->isClicked()) {
                        return $this->postActionRedirect([
                            'returnUrl'       => $this->generateUrl('mautic_dialoghsm_number_index'),
                            'contentTemplate' => 'MauticPlugin\DialogHSMBundle\Controller\WhatsAppNumberController::indexAction',
                            'passthroughVars' => [
                                'activeLink'    => '#mautic_dialoghsm_number_index',
                                'mauticContent' => 'dialoghsm_number',
                            ],
                        ]);
                    }

                    return $this->editAction($request, $entity->getId(), true);
                }
            } else {
                return $this->postActionRedirect([
                    'returnUrl'       => $this->generateUrl('mautic_dialoghsm_number_index'),
                    'contentTemplate' => 'MauticPlugin\DialogHSMBundle\Controller\WhatsAppNumberController::indexAction',
                    'passthroughVars' => [
                        'activeLink'    => '#mautic_dialoghsm_number_index',
                        'mauticContent' => 'dialoghsm_number',
                    ],
                ]);
            }
        }

        return $this->delegateView([
            'viewParameters' => [
                'form'   => $form->createView(),
                'entity' => $entity,
            ],
            'contentTemplate' => '@DialogHSM/WhatsAppNumber/form.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_dialoghsm_number_index',
                'mauticContent' => 'dialoghsm_number',
                'route'         => $this->generateUrl('mautic_dialoghsm_number_action', ['objectAction' => 'new']),
            ],
        ]);
    }

    /**
     * @return Response
     */
    public function editAction(Request $request, int $objectId, bool $ignorePost = false)
    {
        if (!$this->isGrantedAny('dialoghsm:numbers:edit')) {
            return $this->accessDenied();
        }

        $model  = $this->getModel('dialoghsm.whatsappnumber');
        \assert($model instanceof WhatsAppNumberModel);
        $entity = $model->getEntity($objectId);

        $returnUrl      = $this->generateUrl('mautic_dialoghsm_number_index');
        $postActionVars = [
            'returnUrl'       => $returnUrl,
            'contentTemplate' => 'MauticPlugin\DialogHSMBundle\Controller\WhatsAppNumberController::indexAction',
            'passthroughVars' => [
                'activeLink'    => '#mautic_dialoghsm_number_index',
                'mauticContent' => 'dialoghsm_number',
            ],
        ];

        if (null === $entity) {
            return $this->postActionRedirect(array_merge($postActionVars, [
                'flashes' => [[
                    'type'    => 'error',
                    'msg'     => 'dialoghsm.number.error.notfound',
                    'msgVars' => ['%id%' => $objectId],
                ]],
            ]));
        }

        if ($model->isLocked($entity)) {
            return $this->isLocked($postActionVars, $entity, 'dialoghsm.whatsappnumber');
        }

        $action = $this->generateUrl('mautic_dialoghsm_number_action', ['objectAction' => 'edit', 'objectId' => $objectId]);
        $form   = $model->createForm($entity, $this->formFactory, $action);

        if (!$ignorePost && 'POST' === $request->getMethod()) {
            if (!$cancelled = $this->isFormCancelled($form)) {
                if ($valid = $this->isFormValid($form)) {
                    $model->saveEntity($entity, $this->getFormButton($form, ['buttons', 'save'])->isClicked());

                    $this->addFlashMessage(
                        'mautic.core.notice.updated',
                        [
                            '%name%'      => $entity->getName(),
                            '%menu_link%' => 'mautic_dialoghsm_number_index',
                            '%url%'       => $this->generateUrl(
                                'mautic_dialoghsm_number_action',
                                ['objectAction' => 'edit', 'objectId' => $entity->getId()]
                            ),
                        ],
                        'warning'
                    );
                }
            } else {
                $model->unlockEntity($entity);
            }

            if ($cancelled || ($valid && $this->getFormButton($form, ['buttons', 'save'])->isClicked())) {
                return $this->postActionRedirect($postActionVars);
            }
        } else {
            $model->lockEntity($entity);
        }

        return $this->delegateView([
            'viewParameters' => [
                'form'           => $form->createView(),
                'entity'         => $entity,
                'balanceHistory' => $this->balanceHistoryRepository->findAllForNumber($entity->getId()),
            ],
            'contentTemplate' => '@DialogHSM/WhatsAppNumber/form.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_dialoghsm_number_index',
                'mauticContent' => 'dialoghsm_number',
                'route'         => $this->generateUrl(
                    'mautic_dialoghsm_number_action',
                    ['objectAction' => 'edit', 'objectId' => $entity->getId()]
                ),
            ],
        ]);
    }

    /**
     * @return Response
     */
    public function deleteAction(Request $request, int $objectId)
    {
        if (!$this->isGrantedAny('dialoghsm:numbers:delete') || $this->isNonAjaxPost($request)) {
            return $this->accessDenied();
        }

        $returnUrl      = $this->generateUrl('mautic_dialoghsm_number_index');
        $postActionVars = [
            'returnUrl'       => $returnUrl,
            'contentTemplate' => 'MauticPlugin\DialogHSMBundle\Controller\WhatsAppNumberController::indexAction',
            'passthroughVars' => [
                'activeLink'    => '#mautic_dialoghsm_number_index',
                'mauticContent' => 'dialoghsm_number',
            ],
        ];

        $flashes = [];

        if (Request::METHOD_POST === $request->getMethod()) {
            $model  = $this->getModel('dialoghsm.whatsappnumber');
            \assert($model instanceof WhatsAppNumberModel);
            $entity = $model->getEntity($objectId);

            if (null === $entity) {
                $flashes[] = [
                    'type'    => 'error',
                    'msg'     => 'dialoghsm.number.error.notfound',
                    'msgVars' => ['%id%' => $objectId],
                ];
            } elseif ($model->isLocked($entity)) {
                return $this->isLocked($postActionVars, $entity, 'dialoghsm.whatsappnumber');
            } else {
                $model->deleteEntity($entity);
                $flashes[] = [
                    'type'    => 'notice',
                    'msg'     => 'mautic.core.notice.deleted',
                    'msgVars' => ['%name%' => $entity->getName(), '%id%' => $objectId],
                ];
            }
        }

        return $this->postActionRedirect(array_merge($postActionVars, ['flashes' => $flashes]));
    }

    /**
     * Templates do número, para o formulário guiado das ações de campanha novas. Vem do mesmo
     * cache da pré-validação: abrir o formulário não gera chamada à 360dialog enquanto a lista
     * estiver em cache; refresh=1 recarrega (no máximo uma vez a cada 5 min por número).
     *
     * available=false quando a lista não pode ser consultada (provider Meta direto, 360dialog fora
     * do ar) — o formulário cai para o nome do template digitado.
     */
    public function templatesAction(Request $request, int $objectId): JsonResponse
    {
        if (!$this->canListTemplates()) {
            return new JsonResponse(['error' => 'Access denied'], 403);
        }

        $model = $this->getModel('dialoghsm.whatsappnumber');
        \assert($model instanceof WhatsAppNumberModel);
        $entity = $model->getEntity($objectId);

        if (null === $entity || null === $entity->getId()) {
            return new JsonResponse(['error' => 'Number not found'], 404);
        }

        $baseUrl   = $entity->getBaseUrl() ?: $this->partnerConfigProvider->getDefaultBaseUrl();
        $templates = $this->templateResolver->listTemplates(
            (string) $entity->getApiKey(),
            $baseUrl,
            '1' === (string) $request->query->get('refresh', '')
        );

        if (null === $templates) {
            return new JsonResponse(['available' => false, 'templates' => []]);
        }

        return new JsonResponse([
            'available' => true,
            'templates' => array_map(static fn (TemplateDefinition $t): array => [
                'name'     => $t->name,
                'language' => $t->language,
                'status'   => $t->status,
                'category' => $t->category,
                'approved' => null === $t->status || TemplateDefinition::STATUS_APPROVED === $t->status,
                'header'   => ['format' => $t->headerFormat, 'vars' => $t->headerVars, 'text' => $t->headerText],
                'body'     => ['vars' => $t->bodyVars, 'text' => $t->bodyText],
                'footer'   => $t->footerText,
                'buttons'  => array_map(
                    static fn (array $b, int $i): array => ['index' => $i, 'type' => $b['type'], 'vars' => $b['vars'], 'text' => $b['text'] ?? ''],
                    $t->buttons,
                    array_keys($t->buttons)
                ),
                'carousel' => null === $t->carouselCards ? null : count($t->carouselCards),
            ], $templates),
        ]);
    }

    /**
     * Quem monta campanha precisa da lista; o número em si não é exposto (sem apiKey).
     */
    protected function canListTemplates(): bool
    {
        return (bool) $this->security?->isGranted([
            'campaign:campaigns:create',
            'campaign:campaigns:editown',
            'campaign:campaigns:editother',
            'dialoghsm:whatsappmessages:create',
            'dialoghsm:whatsappmessages:editown',
            'dialoghsm:whatsappmessages:editother',
        ], 'MATCH_ONE');
    }

    public function webhookCheckAction(int $objectId): JsonResponse
    {
        if (!$this->isGrantedAny('dialoghsm:numbers:view')) {
            return $this->jsonAccessDenied();
        }

        $model = $this->getModel('dialoghsm.whatsappnumber');
        \assert($model instanceof WhatsAppNumberModel);
        $entity = $model->getEntity($objectId);

        if (null === $entity) {
            return new JsonResponse(['error' => 'Number not found'], 404);
        }

        $result = $this->multiWebhookService->check($entity->getApiKey() ?? '');

        // O token na URL autentica o webhook: quem só pode ver o número não precisa dele.
        foreach ($result['destinations'] ?? [] as $i => $dest) {
            if (isset($dest['url']) && is_string($dest['url'])) {
                $result['destinations'][$i]['url'] = WebhookRegistrar::mask($dest['url']);
            }
        }

        return new JsonResponse($result);
    }

    public function webhookRegisterAction(Request $request, int $objectId): JsonResponse
    {
        if ('POST' !== $request->getMethod()) {
            return new JsonResponse(['error' => 'Method not allowed'], 405);
        }

        if (!$this->isGrantedAny('dialoghsm:numbers:edit') || $this->isNonAjaxPost($request)) {
            return $this->jsonAccessDenied();
        }

        $model = $this->getModel('dialoghsm.whatsappnumber');
        \assert($model instanceof WhatsAppNumberModel);
        $entity = $model->getEntity($objectId);

        if (null === $entity) {
            return new JsonResponse(['error' => 'Number not found'], 404);
        }

        $result = $this->webhookRegistrar->register($entity, $request->getSchemeAndHttpHost());

        return new JsonResponse($result);
    }

    public function balanceCheckAction(Request $request, int $objectId): JsonResponse
    {
        if ('POST' !== $request->getMethod()) {
            return new JsonResponse(['error' => 'Method not allowed'], 405);
        }

        if (!$this->isGrantedAny('dialoghsm:numbers:view') || $this->isNonAjaxPost($request)) {
            return $this->jsonAccessDenied();
        }

        $model = $this->getModel('dialoghsm.whatsappnumber');
        \assert($model instanceof WhatsAppNumberModel);
        $entity = $model->getEntity($objectId);

        if (null === $entity) {
            return new JsonResponse(['error' => 'Number not found'], 404);
        }

        if (empty($entity->getClientId()) || empty($entity->getChannelId())) {
            return new JsonResponse([
                'success' => false,
                'error'   => $this->translator->trans('dialoghsm.number.balance.missing_ids'),
            ], 400);
        }

        $partnerId     = $this->partnerConfigProvider->getPartnerId();
        $partnerApiKey = $this->partnerConfigProvider->getPartnerApiKey();

        if (empty($partnerId) || empty($partnerApiKey)) {
            return new JsonResponse([
                'success' => false,
                'error'   => $this->translator->trans('dialoghsm.number.balance.missing_partner_config'),
            ], 400);
        }

        $result = $this->partnerApi->getChannelBalance(
            $partnerId,
            $partnerApiKey,
            $entity->getClientId(),
            $entity->getChannelId()
        );

        if ($result['success']) {
            $entity->setBalanceInfo($result['balance'], $result['currency'], new \DateTime());
            $entity->setBalanceUsageSnapshot($result['usage']);
            $model->getRepository()->saveEntity($entity);

            $this->balanceAlertService->checkAndNotify($entity, $result['balance'], $result['currency']);

            $this->balanceHistoryRecorder->recordIfNewRecharge(
                $entity,
                $result['last_renewal_date'],
                $result['last_renewal_amount'],
                $result['balance'],
                $result['currency']
            );
        }

        return new JsonResponse([
            'success'          => $result['success'],
            'error'            => $result['error'],
            'balance'          => $entity->getBalance(),
            'currency'         => $entity->getBalanceCurrency(),
            'balanceUpdatedAt' => $entity->getBalanceUpdatedAt()?->format(\DateTimeInterface::ATOM),
        ]);
    }

    protected function getModelName(): string
    {
        return 'dialoghsm.whatsappnumber';
    }

    protected function getDefaultOrderDirection(): string
    {
        return 'ASC';
    }
}
