<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Test\Database\Form;

use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Form\Type\WhatsAppNumberType;
use MauticPlugin\DialogHSMBundle\Test\Database\DatabaseTestCase;
use Symfony\Component\Form\FormFactoryInterface;

/**
 * Formulário real (form factory do kernel): a chave salva nunca volta ao navegador.
 */
class WhatsAppNumberTypeTest extends DatabaseTestCase
{
    private function number(): WhatsAppNumber
    {
        $number = new WhatsAppNumber();
        $number->setName('Numero teste');
        $number->setPhoneNumber('+5511900000501');
        $number->setApiKey('CHAVE_SECRETA_SALVA');

        return $number;
    }

    private function formFor(WhatsAppNumber $number): \Symfony\Component\Form\FormInterface
    {
        /** @var FormFactoryInterface $factory */
        $factory = $this->getService('form.factory');

        return $factory->create(WhatsAppNumberType::class, $number, ['csrf_protection' => false]);
    }

    public function testSavedKeyIsNotRenderedInTheForm(): void
    {
        $view = $this->formFor($this->number())->createView();

        $this->assertSame('', $view['apiKey']->vars['value']);
    }

    public function testSavedKeyIsNotRenderedWhenTheFormIsShownAgainAfterSubmit(): void
    {
        // Formulário reexibido depois do envio (ex.: erro de validação): o PRE_SUBMIT recoloca
        // a chave salva no campo em branco, e sem always_empty ela voltava no value do HTML.
        $form = $this->formFor($this->number());
        $form->submit(['name' => 'Numero teste', 'phoneNumber' => '+5511900000501', 'apiKey' => ''], false);

        $this->assertSame('', $form->createView()['apiKey']->vars['value']);
    }

    public function testBlankKeyKeepsTheSavedOne(): void
    {
        $number = $this->number();
        $form   = $this->formFor($number);

        $form->submit(['name' => 'Numero teste', 'phoneNumber' => '+5511900000501', 'apiKey' => ''], false);

        $this->assertSame('CHAVE_SECRETA_SALVA', $number->getApiKey());
    }

    public function testNewKeyReplacesTheSavedOne(): void
    {
        $number = $this->number();
        $form   = $this->formFor($number);

        $form->submit(['name' => 'Numero teste', 'phoneNumber' => '+5511900000501', 'apiKey' => 'CHAVE_NOVA'], false);

        $this->assertSame('CHAVE_NOVA', $number->getApiKey());
    }
}
