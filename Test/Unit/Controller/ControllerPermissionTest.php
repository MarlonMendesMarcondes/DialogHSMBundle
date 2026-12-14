<?php

declare(strict_types=1);

use MauticPlugin\DialogHSMBundle\Controller\MessageLogController;
use MauticPlugin\DialogHSMBundle\Controller\WhatsAppMessageController;
use MauticPlugin\DialogHSMBundle\Controller\WhatsAppNumberController;
use MauticPlugin\DialogHSMBundle\Entity\MessageLogRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Toda ação das telas do plugin exige a permissão do perfil (Configurações > Perfis) antes de
 * tocar no model: o número carrega a chave da API decifrada e o baseUrl para onde ela vai.
 */
class ControllerPermissionTest extends TestCase
{
    /** @var list<string> */
    private array $asked = [];

    private bool $granted = false;

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T&MockObject
     */
    private function controller(string $class): MockObject
    {
        $controller = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getModel', 'isGrantedAny', 'accessDenied', 'postActionRedirect', 'generateUrl'])
            ->getMock();

        $controller->method('isGrantedAny')->willReturnCallback(function (string ...$permissions): bool {
            $this->asked = $permissions;

            return $this->granted;
        });
        $controller->method('accessDenied')->willReturn(new Response('denied', 403));
        $controller->method('postActionRedirect')->willReturn(new Response('ok'));
        $controller->method('generateUrl')->willReturn('/');

        return $controller;
    }

    private static function ajaxPost(): Request
    {
        $request = Request::create('/s/dialoghsm', 'POST');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        return $request;
    }

    /**
     * @return iterable<string, array{class-string, callable(object, MessageLogRepository): Response, list<string>}>
     */
    public static function actions(): iterable
    {
        $numbersOrMessages = ['dialoghsm:numbers:view', 'dialoghsm:whatsappmessages:view'];

        yield 'número: lista'            => [WhatsAppNumberController::class, fn ($c, $logs) => $c->indexAction(new Request()), ['dialoghsm:numbers:view']];
        yield 'número: novo'             => [WhatsAppNumberController::class, fn ($c, $logs) => $c->newAction(new Request()), ['dialoghsm:numbers:create']];
        yield 'número: editar'           => [WhatsAppNumberController::class, fn ($c, $logs) => $c->editAction(new Request(), 1), ['dialoghsm:numbers:edit']];
        yield 'número: apagar'           => [WhatsAppNumberController::class, fn ($c, $logs) => $c->deleteAction(self::ajaxPost(), 1), ['dialoghsm:numbers:delete']];
        yield 'número: ver webhook'      => [WhatsAppNumberController::class, fn ($c, $logs) => $c->webhookCheckAction(1), ['dialoghsm:numbers:view']];
        yield 'número: registrar webhook' => [WhatsAppNumberController::class, fn ($c, $logs) => $c->webhookRegisterAction(self::ajaxPost(), 1), ['dialoghsm:numbers:edit']];
        yield 'número: consultar saldo'  => [WhatsAppNumberController::class, fn ($c, $logs) => $c->balanceCheckAction(self::ajaxPost(), 1), ['dialoghsm:numbers:view']];
        yield 'mensagem: lista'          => [WhatsAppMessageController::class, fn ($c, $logs) => $c->indexAction(new Request()), ['dialoghsm:whatsappmessages:view']];
        yield 'mensagem: nova'           => [WhatsAppMessageController::class, fn ($c, $logs) => $c->newAction(new Request()), ['dialoghsm:whatsappmessages:create']];
        yield 'mensagem: editar'         => [WhatsAppMessageController::class, fn ($c, $logs) => $c->editAction(new Request(), 1), ['dialoghsm:whatsappmessages:edit']];
        yield 'mensagem: apagar'         => [WhatsAppMessageController::class, fn ($c, $logs) => $c->deleteAction(self::ajaxPost(), 1), ['dialoghsm:whatsappmessages:delete']];
        yield 'log: painel'              => [MessageLogController::class, fn ($c, $logs) => $c->dashboardAction(new Request(), $logs), $numbersOrMessages];
        yield 'log: lista'               => [MessageLogController::class, fn ($c, $logs) => $c->indexAction(new Request(), $logs), $numbersOrMessages];
        yield 'log: limpar fila'         => [MessageLogController::class, fn ($c, $logs) => $c->purgeQueuedAction(new Request(), $logs), ['dialoghsm:numbers:delete']];
    }

    /**
     * @dataProvider actions
     *
     * @param class-string             $class
     * @param callable(object, MessageLogRepository): Response $call
     * @param list<string>             $permissions
     */
    public function testUserWithoutThePermissionIsDeniedBeforeTheModelIsTouched(string $class, callable $call, array $permissions): void
    {
        $controller = $this->controller($class);
        $controller->expects($this->never())->method('getModel');

        $response = $call($controller, $this->createMock(MessageLogRepository::class));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame($permissions, $this->asked);
    }

    /**
     * @return iterable<string, array{class-string, callable(object, Request): Response}>
     */
    public static function postActions(): iterable
    {
        yield 'apagar número'      => [WhatsAppNumberController::class, fn ($c, $r) => $c->deleteAction($r, 1)];
        yield 'registrar webhook'  => [WhatsAppNumberController::class, fn ($c, $r) => $c->webhookRegisterAction($r, 1)];
        yield 'consultar saldo'    => [WhatsAppNumberController::class, fn ($c, $r) => $c->balanceCheckAction($r, 1)];
        yield 'apagar mensagem'    => [WhatsAppMessageController::class, fn ($c, $r) => $c->deleteAction($r, 1)];
    }

    /**
     * O core só confere o token CSRF em POST AJAX: um formulário de outro site chega como POST
     * comum e passaria sem token.
     *
     * @dataProvider postActions
     *
     * @param class-string                      $class
     * @param callable(object, Request): Response $call
     */
    public function testPostOutsideAjaxIsDeniedEvenWithThePermission(string $class, callable $call): void
    {
        $this->granted = true;
        $controller    = $this->controller($class);
        $controller->expects($this->never())->method('getModel');

        $response = $call($controller, Request::create('/s/dialoghsm', 'POST'));

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testAjaxDeleteWithThePermissionReachesTheModel(): void
    {
        $this->granted = true;
        $controller    = $this->controller(WhatsAppMessageController::class);
        $model         = $this->createMock(\MauticPlugin\DialogHSMBundle\Model\WhatsAppMessageModel::class);
        $model->method('getEntity')->willReturn(null);
        $controller->expects($this->once())->method('getModel')->willReturn($model);

        $response = $controller->deleteAction(self::ajaxPost(), 1);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testJsonActionsAnswerDeniedAsJson(): void
    {
        $response = $this->controller(WhatsAppNumberController::class)->webhookCheckAction(1);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(['error' => 'Access denied'], json_decode((string) $response->getContent(), true));
    }
}
