<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Test\Database\Entity;

use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Test\Database\DatabaseTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Telefone único na instância: o webhook é endereçado pelo telefone, então o cadastro recusa um
 * segundo número com o mesmo telefone, mesmo digitado em outro formato.
 */
class WhatsAppNumberUniquePhoneTest extends DatabaseTestCase
{
    private ValidatorInterface $validator;
    private string $phone;
    private int $existingId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator  = $this->getService('validator');
        $this->phone      = '+55119'.random_int(10000000, 99999999);
        $this->existingId = $this->createWhatsAppNumber(['phone_number' => $this->phone]);
    }

    private function newNumber(string $phone): WhatsAppNumber
    {
        return (new WhatsAppNumber())
            ->setName('Teste único')
            ->setPhoneNumber($phone)
            ->setApiKey(str_repeat('k', 24));
    }

    /**
     * @return list<string>
     */
    private function phoneErrors(WhatsAppNumber $number): array
    {
        $errors = [];
        foreach ($this->validator->validate($number) as $violation) {
            if ('phoneNumber' === $violation->getPropertyPath()) {
                $errors[] = (string) $violation->getMessageTemplate();
            }
        }

        return $errors;
    }

    public function testSamePhoneIsRefused(): void
    {
        $this->assertSame(['dialoghsm.number.phone.unique'], $this->phoneErrors($this->newNumber($this->phone)));
    }

    public function testSamePhoneInAnotherFormatIsRefused(): void
    {
        $digits    = substr($this->phone, 1);
        $formatted = '+'.substr($digits, 0, 2).' '.substr($digits, 2, 2).' '.substr($digits, 4, 5).'-'.substr($digits, 9);

        $this->assertSame(['dialoghsm.number.phone.unique'], $this->phoneErrors($this->newNumber($digits)));
        $this->assertSame(['dialoghsm.number.phone.unique'], $this->phoneErrors($this->newNumber($formatted)));
    }

    public function testEditingTheNumberItselfIsAccepted(): void
    {
        $existing = $this->em->find(WhatsAppNumber::class, $this->existingId);
        $existing->setName('Renomeado');

        $this->assertSame([], $this->phoneErrors($existing));
    }

    public function testAnotherPhoneIsAccepted(): void
    {
        $this->assertSame([], $this->phoneErrors($this->newNumber('+55119'.random_int(10000000, 99999999))));
    }
}
