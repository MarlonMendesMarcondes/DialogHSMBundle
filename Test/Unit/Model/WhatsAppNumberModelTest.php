<?php

declare(strict_types=1);

use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumberRepository;
use MauticPlugin\DialogHSMBundle\Model\WhatsAppNumberModel;
use PHPUnit\Framework\TestCase;

class WhatsAppNumberModelTest extends TestCase
{
    private function model(bool $isNew): WhatsAppNumberModel
    {
        $model = $this->getMockBuilder(WhatsAppNumberModel::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isNewEntity', 'setTimestamps', 'dispatchEvent', 'getRepository'])
            ->getMock();
        $model->method('isNewEntity')->willReturn($isNew);
        $model->method('getRepository')->willReturn($this->createMock(WhatsAppNumberRepository::class));

        return $model;
    }

    public function testNewNumberIsSavedWithWebhookToken(): void
    {
        $number = new WhatsAppNumber();

        $this->model(true)->saveEntity($number);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', (string) $number->getWebhookToken());
        $this->assertNull($number->getWebhookTokenDate());
    }

    public function testExistingNumberWithoutTokenIsNotChangedOnSave(): void
    {
        $number = new WhatsAppNumber();

        $this->model(false)->saveEntity($number);

        $this->assertNull($number->getWebhookToken());
    }
}
