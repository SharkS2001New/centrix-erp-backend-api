<?php

namespace Tests\Unit\Sales;

use App\Services\Kra\SalesVatCalculator;
use App\Services\Sales\SalesVatSettings;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SalesVatSettingsTest extends TestCase
{
    #[Test]
    public function missing_key_defaults_to_enabled(): void
    {
        $this->assertTrue(SalesVatSettings::enabled([]));
        $this->assertTrue(SalesVatSettings::enabled(['default_tax_rate' => 16]));
    }

    #[Test]
    public function falsey_values_disable_vat(): void
    {
        $this->assertFalse(SalesVatSettings::enabled(['enable_vat' => false]));
        $this->assertFalse(SalesVatSettings::enabled(['enable_vat' => 0]));
        $this->assertFalse(SalesVatSettings::enabled(['enable_vat' => 'false']));
        $this->assertFalse(SalesVatSettings::enabled(['enable_vat' => 'off']));
    }

    #[Test]
    public function capability_overrides_force_display_flags_off(): void
    {
        $sales = SalesVatSettings::applyCapabilityOverrides([
            'enable_vat' => false,
            'show_invoice_vat_details' => true,
            'show_proforma_vat_note' => true,
        ]);

        $this->assertFalse($sales['enable_vat']);
        $this->assertFalse($sales['show_invoice_vat_details']);
        $this->assertFalse($sales['show_proforma_vat_note']);
    }

    #[Test]
    public function line_vat_is_zero_when_disabled(): void
    {
        $product = (object) [
            'vat' => (object) ['vat_percentage' => 16],
        ];

        $this->assertSame(
            0.0,
            SalesVatCalculator::lineVatForProduct(116.0, $product, ['enable_vat' => false]),
        );
        $this->assertSame(
            16.0,
            SalesVatCalculator::lineVatForProduct(116.0, $product, ['enable_vat' => true]),
        );
    }
}
