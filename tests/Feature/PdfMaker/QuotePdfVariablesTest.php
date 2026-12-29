<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://opensource.org/licenses/AAL
 */

namespace Tests\Feature\PdfMaker;

use App\Utils\HtmlEngine;
use Tests\MockAccountData;
use Tests\TestCase;

class QuotePdfVariablesTest extends TestCase
{
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    public function testQuotePdfVariablesUseTranslatedDurationAndEmptySwissQr(): void
    {
        $invitation = $this->quote->invitations()->firstOrFail();
        $variables = (new HtmlEngine($invitation))->generateLabelsAndValues();

        $this->assertSame(
            ctrans('texts.duration'),
            $variables['labels']['$product.time_coefficient_name_label']
        );
        $this->assertNotSame(
            'texts.time_coefficient_name',
            $variables['labels']['$product.time_coefficient_name_label']
        );
        $this->assertSame('', $variables['values']['$swiss_qr']);
        $this->assertSame('', $variables['values']['$swiss_qr_raw']);
    }
}
