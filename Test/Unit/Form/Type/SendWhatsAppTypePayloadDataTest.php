<?php

declare(strict_types=1);

use Mautic\CoreBundle\Form\DataTransformer\SortableListTransformer;
use MauticPlugin\DialogHSMBundle\Form\Type\SendWhatsAppTemplateQueueType;
use MauticPlugin\DialogHSMBundle\Form\Type\SendWhatsAppTemplateType;
use MauticPlugin\DialogHSMBundle\Form\Type\SendWhatsAppType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;

/**
 * payload_data fora do formato do SortableListTransformer (texto, número, 'list' texto) derrubava o
 * modal da ação: TypeError no setData e, na chamada seguinte, "A cycle was detected" (500 na FEI
 * em 2026-12-01). Os listeners do formulário normalizam o valor antes de o core tocar nele.
 */
class SendWhatsAppTypePayloadDataTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: array<mixed>|null}>
     */
    public static function payloadProvider(): array
    {
        $list = ['list' => [['label' => 'content', 'value' => 'tpl']]];

        return [
            'null fica null'               => [null, null],
            'lista válida intacta'         => [$list, $list],
            'array sem list intacto'       => [[], []],
            'texto vazio'                  => ['', ['list' => []]],
            'texto qualquer'               => ['abc', ['list' => []]],
            'texto JSON de lista'          => [json_encode($list), $list],
            'texto JSON null'              => ['null', ['list' => []]],
            'número'                       => [42, ['list' => []]],
            'booleano'                     => [false, ['list' => []]],
            'list texto'                   => [['list' => 'abc'], ['list' => []]],
            'list null'                    => [['list' => null], ['list' => []]],
        ];
    }

    /**
     * @dataProvider payloadProvider
     *
     * @param array<mixed>|null $expected
     */
    public function testNormalizePayloadData(mixed $input, ?array $expected): void
    {
        $this->assertSame($expected, SendWhatsAppType::normalizePayloadData($input));
    }

    /**
     * O que sai da normalização tem que passar pelo transformer do core nos dois sentidos — é ele
     * que lançava o TypeError.
     *
     * @dataProvider payloadProvider
     */
    public function testNormalizedValueIsAcceptedByCoreTransformer(mixed $input): void
    {
        $transformer = new SortableListTransformer(true, false);
        $normalized  = SendWhatsAppType::normalizePayloadData($input);

        $this->assertIsArray($transformer->transform($normalized));
        $this->assertIsArray($transformer->reverseTransform($normalized));
    }

    /**
     * @return array<string, array{0: SendWhatsAppType}>
     */
    public static function typeProvider(): array
    {
        return [
            'legado direto/fila' => [new SendWhatsAppType()],
            'template direto'    => [new SendWhatsAppTemplateType()],
            'template fila'      => [new SendWhatsAppTemplateQueueType()],
        ];
    }

    /**
     * @dataProvider typeProvider
     */
    public function testOpeningTheActionNormalizesPayloadData(SendWhatsAppType $type): void
    {
        $data = $this->dispatch($type, FormEvents::PRE_SET_DATA, ['whatsapp_number' => '1', 'payload_data' => 'abc']);

        $this->assertSame(['list' => []], $data['payload_data']);
        $this->assertSame('1', $data['whatsapp_number']);
    }

    /**
     * @dataProvider typeProvider
     */
    public function testSubmittingTheActionNormalizesPayloadData(SendWhatsAppType $type): void
    {
        $data = $this->dispatch($type, FormEvents::PRE_SUBMIT, ['whatsapp_number' => '1', 'payload_data' => '']);

        $this->assertSame(['list' => []], $data['payload_data']);
    }

    public function testMissingPayloadDataIsNotAdded(): void
    {
        $data = $this->dispatch(new SendWhatsAppType(), FormEvents::PRE_SUBMIT, ['whatsapp_number' => '1']);

        $this->assertArrayNotHasKey('payload_data', $data);
    }

    public function testLegacyFieldsStillMigrateToPayloadData(): void
    {
        $data = $this->dispatch(new SendWhatsAppType(), FormEvents::PRE_SET_DATA, ['template_name' => 'tpl', 'body_params' => "a\nb"]);

        $this->assertSame([
            ['label' => 'content', 'value' => 'tpl'],
            ['label' => 'template', 'value' => 'tpl'],
            ['label' => 'param', 'value' => 'a'],
            ['label' => 'param', 'value' => 'b'],
        ], $data['payload_data']['list']);
    }

    /**
     * Roda, em ordem, os listeners que o tipo registra para $eventName e devolve os dados finais.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function dispatch(SendWhatsAppType $type, string $eventName, array $data): array
    {
        $listeners = [];
        $builder   = $this->createMock(FormBuilderInterface::class);
        $builder->method('add')->willReturn($builder);
        $builder->method('remove')->willReturn($builder);
        $builder->method('addEventListener')->willReturnCallback(function (string $name, callable $listener) use (&$listeners, $builder) {
            $listeners[$name][] = $listener;

            return $builder;
        });

        $type->buildForm($builder, []);

        $event = new FormEvent($this->createMock(FormInterface::class), $data);
        foreach ($listeners[$eventName] ?? [] as $listener) {
            $listener($event);
        }

        return $event->getData();
    }
}
