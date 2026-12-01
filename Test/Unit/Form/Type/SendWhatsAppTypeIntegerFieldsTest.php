<?php

declare(strict_types=1);

use MauticPlugin\DialogHSMBundle\Form\Type\SendWhatsAppTemplateQueueType;
use MauticPlugin\DialogHSMBundle\Form\Type\SendWhatsAppTemplateType;
use MauticPlugin\DialogHSMBundle\Form\Type\SendWhatsAppType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;

/**
 * No "Adicionar" do modal o core usa o POST como dado inicial do formulário: um campo numérico em
 * branco chegava como '' ao IntegerType, que lançava no meio do setData e travava o campo; o
 * redesenho do modal virava "A cycle was detected" (500 na FEI em 2026-12-01, ação de envio direta).
 */
class SendWhatsAppTypeIntegerFieldsTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: int|null}>
     */
    public static function valueProvider(): array
    {
        return [
            'texto vazio'        => ['', null],
            'só espaços'         => ['  ', null],
            'texto não numérico' => ['abc', null],
            'número em texto'    => ['15', 15],
            'número com espaços' => [' 7 ', 7],
            'zero em texto'      => ['0', 0],
            'inteiro'            => [30, 30],
            'null'               => [null, null],
            'float'              => [2.0, 2],
            'array'              => [['x'], null],
        ];
    }

    /**
     * @dataProvider valueProvider
     */
    public function testNormalizesEveryIntegerField(mixed $input, ?int $expected): void
    {
        $data = array_fill_keys(SendWhatsAppType::INTEGER_FIELDS, $input);

        $normalized = SendWhatsAppType::normalizeIntegerFields($data);

        foreach (SendWhatsAppType::INTEGER_FIELDS as $field) {
            $this->assertSame($expected, $normalized[$field], $field);
        }
    }

    public function testOtherFieldsAreUntouched(): void
    {
        $data = ['whatsapp_number' => '1', 'hsm_template' => '', 'queue_override' => 'batch_paced'];

        $this->assertSame($data, SendWhatsAppType::normalizeIntegerFields($data));
    }

    /**
     * @return array<string, array{0: SendWhatsAppType, 1: array<string, mixed>}>
     */
    public static function postedDataProvider(): array
    {
        return [
            'template direto (POST real da FEI)' => [new SendWhatsAppTemplateType(), [
                'whatsapp_number'       => '1',
                'hsm_template'          => '25_2_concultor_de_relacionamento',
                'hsm_language'          => 'pt_BR',
                'hsm_params'            => '{"body":[{"source":"field","field":"firstname"}]}',
                'recipient_phone_field' => 'mobileresponsaveispagos',
                'send_delay'            => '',
                'batch_limit'           => '',
            ]],
            'template fila com lotes em branco' => [new SendWhatsAppTemplateQueueType(), [
                'whatsapp_number'    => '1',
                'queue_override'     => 'batch_paced',
                'paced_lot_size'     => '',
                'paced_lot_interval' => '',
            ]],
        ];
    }

    /**
     * @dataProvider postedDataProvider
     *
     * @param array<string, mixed> $posted
     */
    public function testOpeningWithPostedDataLeavesNoBlankInteger(SendWhatsAppType $type, array $posted): void
    {
        $data = $this->dispatch($type, FormEvents::PRE_SET_DATA, $posted);

        foreach (SendWhatsAppType::INTEGER_FIELDS as $field) {
            if (array_key_exists($field, $posted)) {
                $this->assertNull($data[$field], $field);
            }
        }
        $this->assertSame($posted['whatsapp_number'], $data['whatsapp_number']);
    }

    /**
     * empty_data fica no formato de exibição do IntegerType (texto). Com 0 inteiro, o campo deixado
     * em branco era rejeitado ("Este valor não é válido") e o modal era redesenhado com erro.
     */
    public function testBlankThrottleFieldsFallBackToZeroAsText(): void
    {
        $options = [];
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->method('add')->willReturnCallback(function (string $name, ?string $class = null, array $opts = []) use (&$options, $builder) {
            $options[$name] = $opts;

            return $builder;
        });
        $builder->method('addEventListener')->willReturn($builder);

        (new SendWhatsAppType())->buildForm($builder, []);

        foreach (['send_delay', 'batch_limit'] as $field) {
            $this->assertSame('0', $options[$field]['empty_data'], $field);
            $this->assertArrayNotHasKey('data', $options[$field], $field.': data sobrescreve o valor salvo ao editar');
        }
    }

    /**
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
