<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Form\Type;

use Mautic\CoreBundle\Form\Type\SortableListType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;

class SendWhatsAppType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add(
            'whatsapp_number',
            WhatsAppNumberListType::class,
            [
                'label'       => 'dialoghsm.campaign.whatsapp_number',
                'label_attr'  => ['class' => 'control-label'],
                'multiple'    => false,
                'required'    => true,
                'constraints' => [new NotBlank()],
            ]
        );

        $builder->add(
            'payload_data',
            SortableListType::class,
            [
                'required'        => false,
                'label'           => 'dialoghsm.campaign.payload_data',
                'option_required' => false,
                'with_labels'     => true,
            ]
        );

        $builder->add(
            'send_delay',
            IntegerType::class,
            [
                'label'      => 'dialoghsm.campaign.send_delay',
                'label_attr' => ['class' => 'control-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'min'     => 0,
                    'max'     => 60,
                    'tooltip' => 'dialoghsm.campaign.send_delay.tooltip',
                ],
                'required'    => false,
                // Sem 'data': essa opção sobrescreve o valor salvo ao abrir a edição, e salvar a
                // ação (ex.: para trocar o payload) gravava 0 sem o usuário perceber.
                'empty_data'  => '0', // formato de exibição (texto): 0 inteiro invalidava o campo em branco
                'constraints' => [new Range(['min' => 0, 'max' => 60])],
                'help'        => 'dialoghsm.campaign.send_delay.help',
            ]
        );

        $builder->add(
            'batch_limit',
            IntegerType::class,
            [
                'label'      => 'dialoghsm.campaign.batch_limit',
                'label_attr' => ['class' => 'control-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'min'     => 0,
                    'max'     => 10000,
                    'tooltip' => 'dialoghsm.campaign.batch_limit.tooltip',
                ],
                'required'    => false,
                // Sem 'data': essa opção sobrescreve o valor salvo ao abrir a edição, e salvar a
                // ação (ex.: para trocar o payload) gravava 0 sem o usuário perceber.
                'empty_data'  => '0', // formato de exibição (texto): 0 inteiro invalidava o campo em branco
                'constraints' => [new Range(['min' => 0, 'max' => 10000])],
                'help'        => 'dialoghsm.campaign.batch_limit.help',
            ]
        );

        // Convert legacy data format to new payload_data format
        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
            $data = $event->getData();
            if (!is_array($data)) {
                return;
            }

            if (array_key_exists('payload_data', $data)) {
                $data['payload_data'] = self::normalizePayloadData($data['payload_data']);
            }

            $data = self::normalizeIntegerFields($data);
            $event->setData($data);

            // Migrate old fields to payload_data if needed
            if (!isset($data['payload_data']) && (isset($data['template_name']) || isset($data['body_params']))) {
                $list = [];

                if (!empty($data['template_name'])) {
                    $list[] = ['label' => 'content', 'value' => $data['template_name']];
                    $list[] = ['label' => 'template', 'value' => $data['template_name']];
                }

                if (!empty($data['body_params'])) {
                    $bodyParams = $data['body_params'];
                    if (is_string($bodyParams)) {
                        foreach (explode("\n", $bodyParams) as $line) {
                            $line = trim($line);
                            if ('' !== $line) {
                                $list[] = ['label' => 'param', 'value' => $line];
                            }
                        }
                    }
                }

                $data['payload_data'] = ['list' => $list];
                $event->setData($data);
            }
        });

        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event): void {
            $data = $event->getData();
            if (is_array($data) && array_key_exists('payload_data', $data)) {
                $data['payload_data'] = self::normalizePayloadData($data['payload_data']);
                $event->setData($data);
            }
        });
    }

    /**
     * Campos IntegerType das ações de envio (diretas, fila e lotes programados).
     */
    public const INTEGER_FIELDS = ['send_delay', 'batch_limit', 'paced_lot_size', 'paced_lot_interval'];

    /**
     * No "Adicionar" do modal, o EventController do core usa o próprio POST como dado inicial do
     * formulário. Campo numérico deixado em branco chega como '' e o IntegerType não converte texto
     * vazio: lança no meio do setData, o campo fica travado e o redesenho do modal vira "A cycle was
     * detected" (500). Vazio ou não numérico vira null (o campo usa o empty_data); número em texto vira int.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function normalizeIntegerFields(array $data): array
    {
        foreach (self::INTEGER_FIELDS as $field) {
            if (!array_key_exists($field, $data) || null === $data[$field] || is_int($data[$field])) {
                continue;
            }

            $value        = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
            $data[$field] = is_numeric($value) ? (int) $value : null;
        }

        return $data;
    }

    /**
     * Deixa o payload_data no formato que o SortableListTransformer do core aceita: null ou array
     * com 'list' array. Em qualquer outro formato (texto, número, 'list' texto) o transformer lança
     * TypeError no meio do setData; o formulário fica travado e a chamada seguinte vira
     * "A cycle was detected" (500 no modal da ação). Texto com JSON de lista é aproveitado; o resto
     * vira lista vazia.
     *
     * @return array<mixed>|null
     */
    public static function normalizePayloadData(mixed $value): ?array
    {
        if (null === $value) {
            return null;
        }

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (!is_array($value)) {
            return ['list' => []];
        }

        if (array_key_exists('list', $value) && !is_array($value['list'])) {
            $value['list'] = [];
        }

        return $value;
    }

    public function getBlockPrefix(): string
    {
        return 'dialoghsm_send_whatsapp';
    }
}
