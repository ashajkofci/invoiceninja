<?php

namespace Tests\Unit;

use App\Helpers\SwissQr\SwissQrGenerator;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Presenters\ClientPresenter;
use App\Models\Presenters\CompanyPresenter;
use PHPUnit\Framework\TestCase;

class SwissQrImageTest extends TestCase
{
    public function testPaymentPartContainsPngQrImage(): void
    {
        $companyPresenter = $this->createStub(CompanyPresenter::class);
        $companyPresenter->method('name')->willReturn('Example Company');
        $companyPresenter->method('qr_iban')->willReturn('CH4431999123000889012');
        $companyPresenter->method('besr_id')->willReturn('210000');
        $company = $this->getMockBuilder(Company::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['present'])
            ->getMock();
        $company->method('present')->willReturn($companyPresenter);
        $company->settings = (object) [
            'address1' => 'Example Street',
            'address2' => '1',
            'postal_code' => '2501',
            'city' => 'Biel',
        ];

        $clientPresenter = $this->createStub(ClientPresenter::class);
        $clientPresenter->method('name')->willReturn('Example Customer');
        $client = $this->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['present', 'locale'])
            ->getMock();
        $client->method('present')->willReturn($clientPresenter);
        $client->method('locale')->willReturn('en');
        $client->address1 = 'Example Street';
        $client->address2 = '2';
        $client->postal_code = '2501';
        $client->city = 'Biel';

        $invoice = (new \ReflectionClass(Invoice::class))->newInstanceWithoutConstructor();
        $invoice->setRelation('client', $client);
        $invoice->number = '12345';
        $invoice->status_id = Invoice::STATUS_DRAFT;
        $invoice->amount = 123.45;
        $invoice->partial = 0;

        $html = html_entity_decode((new SwissQrGenerator($invoice, $company))->run(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        self::assertStringContainsString('data:image/png;base64,', $html);
        self::assertStringContainsString('id="qr-bill-swiss-qr-image"', $html);
        self::assertStringContainsString('Example Street 1', $html);
    }
}
