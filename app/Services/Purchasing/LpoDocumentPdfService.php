<?php

namespace App\Services\Purchasing;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\Supplier;
use App\Services\Background\ReportBrandingService;
use App\Services\Erp\GeneralSettingsResolver;
use App\Services\LpoModuleService;
use App\Services\Print\OrgDocumentThemeService;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * API / Manager LPO PDF — content + visual themes aligned with ERP
 * `buildLpoPrintHtml` / Printouts → LPO document template.
 */
class LpoDocumentPdfService
{
    public function __construct(
        protected LpoModuleService $lpoModule,
        protected ReportBrandingService $branding,
        protected OrgDocumentThemeService $themes,
    ) {}

    /**
     * @return array{binary: string, filename: string}
     */
    public function buildForLpo(int $lpoNo, int $organizationId, $viewer = null): array
    {
        $summary = $this->lpoModule->summary($lpoNo, $organizationId, $viewer);
        $lpo = is_array($summary['lpo'] ?? null) ? $summary['lpo'] : [];
        $lines = is_array($summary['lines'] ?? null) ? $summary['lines'] : [];

        $organization = Organization::query()->find($organizationId);
        $branchId = (int) ($viewer?->branch_id ?? 0);
        $branch = $branchId > 0
            ? Branch::query()
                ->where('organization_id', $organizationId)
                ->find($branchId)
            : null;
        $procurement = $organization
            ? ProcurementSettingsResolver::forOrganization($organization)
            : ProcurementSettingsResolver::forOrganizationId($organizationId);
        $generalSettings = $organization
            ? GeneralSettingsResolver::forOrganization($organization)
            : GeneralSettingsResolver::forOrganizationId($organizationId);
        $branding = $organization
            ? $this->branding->forOrganization($organization)
            : $this->branding->forOrganizationId($organizationId);
        $logoLayout = [
            'show' => (bool) ($generalSettings['print_logo_lpo_show'] ?? true),
            'position' => (string) ($generalSettings['print_logo_lpo_position'] ?? 'right'),
            'size' => (string) ($generalSettings['print_logo_lpo_size'] ?? 'medium'),
        ];
        if (! $logoLayout['show'] && in_array($branding['display'] ?? '', ['logo', 'logo_and_name'], true)) {
            $branding['display'] = 'name';
        } elseif (
            $logoLayout['show']
            && ! empty($branding['logo_data_uri'])
            && ($branding['display'] ?? '') === 'name'
        ) {
            $branding['display'] = 'logo_and_name';
        }

        $supplier = null;
        $supplierId = (int) ($lpo['supplier_id'] ?? 0);
        if ($supplierId > 0) {
            $supplier = Supplier::query()->find($supplierId);
        }

        $printedBy = trim((string) ($viewer?->full_name ?? ''));
        if ($printedBy === '') {
            $printedBy = trim((string) ($viewer?->username ?? ''));
        }

        $html = $this->buildHtml(
            $lpo,
            $lines,
            $branding,
            $procurement,
            $supplier,
            $organization,
            $branch,
            $printedBy,
            $logoLayout,
        );
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $po = (string) ($lpo['po_number'] ?? $lpo['lpo_no'] ?? $lpoNo);
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $po) ?: ('LPO-'.$lpoNo);

        return [
            'binary' => $dompdf->output(),
            'filename' => $safe.'.pdf',
        ];
    }

    /**
     * @param  array<string, mixed>  $lpo
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $branding
     * @param  array<string, mixed>  $procurement
     */
    protected function buildHtml(
        array $lpo,
        array $lines,
        array $branding,
        array $procurement,
        ?Supplier $supplier,
        ?Organization $organization,
        ?Branch $branch,
        string $printedBy,
        array $logoLayout,
    ): string {
        $e = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $money = static fn ($value) => number_format((float) $value, 2);

        $templateId = (string) ($procurement['lpo_document_template'] ?? 'default');
        $theme = $this->themes->themeFor($templateId);
        $accent = $theme['accent'] ?? '#2563eb';

        $po = (string) ($lpo['po_number'] ?? $lpo['lpo_no'] ?? '');
        $supplierName = (string) ($lpo['supplier_name'] ?? $supplier?->supplier_name ?? 'Supplier');
        $supplierAddress = trim((string) ($supplier?->address ?? ''));
        $supplierEmail = (string) ($lpo['supplier_email'] ?? $supplier?->email ?? '—');
        $supplierPhone = (string) ($lpo['supplier_phone'] ?? $supplier?->phone ?? $supplier?->alternate_phone ?? '—');
        $supplierPin = trim((string) ($supplier?->tax_pin ?? ''));
        $supplierTown = trim((string) ($supplier?->town ?? ''));

        $orderDate = $this->formatDate($lpo['order_date'] ?? $lpo['created_at'] ?? null);
        $dueDate = $this->formatDate($lpo['due_date'] ?? null);
        $buyerAddress = trim((string) ($branch?->branch_address ?? ''))
            ?: trim((string) ($organization?->org_address ?? ''));
        $delivery = trim((string) ($lpo['delivery_address'] ?? '')) ?: ($buyerAddress !== '' ? $buyerAddress : '—');
        $paymentTerms = trim((string) ($lpo['terms'] ?? '')) ?: '—';
        $ref = trim((string) ($lpo['reference_number'] ?? ''));

        $subtotal = (float) ($lpo['subtotal'] ?? max(0, (float) ($lpo['net_amount'] ?? 0) - (float) ($lpo['vat_amount'] ?? 0)));
        $vat = (float) ($lpo['vat_amount'] ?? 0);
        $total = (float) ($lpo['net_amount'] ?? $lpo['total_amount'] ?? ($subtotal + $vat));
        $costPriceIncludesVat = (bool) ($lpo['cost_price_includes_vat'] ?? true);

        $validityDays = $this->validityDays($lpo, $procurement);
        $deliveryNotes = $this->multilineLines((string) ($lpo['instructions'] ?? ''));
        if ($deliveryNotes === []) {
            $deliveryNotes = $this->multilineLines((string) ($procurement['lpo_print_delivery_notes'] ?? ''));
        }
        if ($deliveryNotes === []) {
            $deliveryNotes = [
                'Order valid for 7 days from the date of this LPO.',
                'No goods shall be received without an Invoice or Delivery note.',
                'Please quote LPO number in all delivery notes and invoices.',
                'Kindly attach a copy of LPO to the invoices / Delivery notes.',
                'Partial delivery shall be treated as full delivery and should be accompanied by an invoice.',
                'Any pending LPO balance shall warrant a new LPO to be raised.',
                'No over supply will be accepted.',
                'Ensure our KRA PIN is captured in all invoices.',
                'No short expiries shall be accepted.',
            ];
        }
        $kebsWarning = trim((string) ($procurement['lpo_print_kebs_warning'] ?? ''))
            ?: 'WE WILL ONLY RECEIVE PRODUCTS WITH K.E.B.S MARK / CERTIFICATE';
        $vatNote = trim((string) ($procurement['lpo_print_vat_note'] ?? ''))
            ?: 'VAT amount will not be paid on invoices without ETR receipt';
        $footerLines = $this->multilineLines((string) ($procurement['lpo_print_footer_lines'] ?? ''));
        if ($footerLines === []) {
            $footerLines = [
                'No Oversupply will be accepted.',
                'This order is not valid unless sent directly OR Signed by an authorised Signatory of {organization}.',
                'ORDER ONLY VALID FOR {days} DAYS FROM ABOVE DATE.',
            ];
        }
        $organizationName = trim((string) ($branding['organization_name'] ?? $organization?->org_name ?? ''));
        $footerLines = array_map(
            fn ($line) => str_replace(
                ['{organization}', '{days}'],
                [$organizationName !== '' ? $organizationName : 'the company', (string) $validityDays],
                $line,
            ),
            $footerLines,
        );

        $checkedBy = trim((string) ($lpo['checked_by_name'] ?? $procurement['lpo_print_checked_by'] ?? ''));
        $authorisedBy = trim((string) (
            $lpo['authorised_by_name']
            ?? $lpo['approved_by_name']
            ?? $procurement['lpo_print_authorised_by']
            ?? ''
        ));
        $preparedBy = trim((string) ($lpo['created_by_name'] ?? $lpo['prepared_by_name'] ?? ''));
        if ($preparedBy === '') {
            $preparedBy = $printedBy;
        }

        $orgPhones = $this->orgPhonesLine($organization, $branch, $procurement);

        $rows = '';
        foreach ($lines as $i => $line) {
            $qty = (float) ($line['ordered_qty'] ?? 0);
            $unit = (float) ($line['cost_price'] ?? 0);
            $lineAmount = (float) ($line['line_total'] ?? ($qty * $unit));
            $rate = (float) ($line['vat_rate'] ?? 0);
            if ($costPriceIncludesVat) {
                $lineGross = $lineAmount;
                $lineVat = (float) ($line['vat_amount'] ?? ($rate > 0 ? round($lineGross - ($lineGross / (1 + $rate / 100)), 2) : 0.0));
                $displayAmount = $lineGross;
            } else {
                $lineVat = (float) ($line['vat_amount'] ?? round(
                    $lineAmount * LpoModuleService::LPO_EXCLUSIVE_VAT_RATE / 100,
                    2,
                ));
                $lineGross = round($lineAmount + $lineVat, 2);
                $displayAmount = $lineAmount;
            }
            $pkg = strtolower((string) ($line['packaging_label'] ?? $line['package_name'] ?? $line['uom'] ?? '—'));
            $productName = (string) ($line['product_name'] ?? $line['product_code'] ?? '—');
            $sizeLabel = trim((string) ($line['size_label'] ?? ''));
            if ($sizeLabel !== '' && ! str_contains($productName, 'Size '.$sizeLabel)) {
                $productName .= ' (Size '.$sizeLabel.')';
            }
            $rows .= '<tr>'
                .'<td class="c">'.($i + 1).'</td>'
                .'<td>'.$e($productName).'</td>'
                .'<td>'.$e($pkg).'</td>'
                .'<td class="r">'.$money($qty).'</td>'
                .'<td class="r">'.$money($unit).'</td>'
                .'<td class="r">'.$money($lineVat).'</td>'
                .'<td class="r">'.$money($displayAmount).'</td>'
                .'</tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="7">No line items</td></tr>';
        }

        // Watermark is company name only when org has show_watermark_on_documents enabled.
        $watermarkHtml = $this->branding->buildWatermarkHtml($branding);
        $wmStyles = $this->branding->documentStyles()['watermark'] ?? '';

        $titleBand = $this->themes->titleBandHtml($theme, 'LOCAL PURCHASE ORDER', $po);
        $proHeader = $this->buildProfessionalHeaderHtml(
            $branding,
            $organization,
            $branch,
            $orgPhones,
            $logoLayout,
            $e,
        );
        $themeCss = $this->themes->themeCss($theme);
        $logoCss = '
            .org-logo-left{text-align:left;}
            .org-header-centered{text-align:center;}
            .org-header-centered img{display:block;margin:0 auto 6px;}
            .org-header-centered .org-block{text-align:center;}
        ';

        $notesHtml = '';
        if ($deliveryNotes !== []) {
            $notesHtml .= '<div class="block"><strong class="accent">Delivery notes</strong><ul>';
            foreach ($deliveryNotes as $note) {
                $notesHtml .= '<li>'.$e($note).'</li>';
            }
            $notesHtml .= '</ul></div>';
        }
        if ($kebsWarning !== '') {
            $notesHtml .= '<p class="warn">'.$e($kebsWarning).'</p>';
        }
        if ($vatNote !== '') {
            $notesHtml .= '<p class="muted">'.$e($vatNote).'</p>';
        }

        $footerHtml = '';
        foreach ($footerLines as $line) {
            $footerHtml .= '<div>'.$e($line).'</div>';
        }
        $docFooter = trim((string) ($branding['document_footer_text'] ?? ''));
        if ($docFooter !== '') {
            $footerHtml .= '<div>'.$e($docFooter).'</div>';
        }

        $sig = static function (string $label, string $name) use ($e): string {
            $value = $name !== '' ? $name : '________________';

            return '<div class="sig"><div class="sig-line"></div><div class="sig-label">'.$e($label).'</div>'
                .'<div class="sig-name">'.$e($value).'</div></div>';
        };

        $metaHtml = '<ul class="meta-list">'
            .'<li><span class="k">Date</span> '.$e($orderDate).'</li>'
            .'<li><span class="k">Supplier Name</span> <strong>'.$e($supplierName).'</strong></li>'
            .'<li><span class="k">Supplier Address</span> '.($supplierAddress !== '' ? $e($supplierAddress) : '—').'</li>'
            .'<li><span class="k">LPO Number</span> <strong>'.$e($po).'</strong></li>'
            .'<li><span class="k">Supplier PIN</span> '.($supplierPin !== '' ? $e($supplierPin) : '—').'</li>'
            .'<li><span class="k">Email</span> '.$e($supplierEmail).'</li>'
            .'<li><span class="k">Phone</span> '.$e($supplierPhone).'</li>'
            .'<li><span class="k">Town</span> '.($supplierTown !== '' ? $e($supplierTown) : '—').'</li>'
            .'<li><span class="k">Terms of Payment</span> '.$e($paymentTerms).'</li>'
            .'<li><span class="k">Valid Until</span> '.$e($dueDate).'</li>'
            .'<li><span class="k">Deliver At</span> '.$e($delivery).'</li>'
            .($ref !== '' ? '<li><span class="k">Your Ref</span> '.$e($ref).'</li>' : '')
            .'</ul>';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
            body{color:#0f172a;font-size:10.5px;}
            '.$themeCss.'
            '.$wmStyles.'
            '.$logoCss.'
            h1.doc-title{font-size:15px;margin:4px 0 2px;letter-spacing:0.04em;}
            .po-no{font-size:12px;font-weight:700;margin:0 0 8px;}
            table.items{width:100%;border-collapse:collapse;margin-top:6px;}
            table.items th,table.items td{padding:5px 4px;font-size:9.5px;}
            table.items th{font-size:9px;}
            .c{text-align:center;} .r{text-align:right;}
            .totals{width:240px;margin-left:auto;margin-top:8px;border-collapse:collapse;}
            .totals td{border:none;padding:2px 0;}
            .totals .grand{font-weight:700;padding-top:5px;}
            .block{margin-top:10px;} .block ul{margin:4px 0 0 16px;padding:0;}
            .warn{color:#9a3412;font-weight:600;margin-top:8px;}
            .muted{color:#64748b;margin-top:4px;}
            .sigs{display:table;width:100%;margin-top:22px;}
            .sig{display:table-cell;width:33%;padding-right:10px;vertical-align:top;}
            .sig-line{border-top:1px solid #94a3b8;margin-top:28px;margin-bottom:4px;}
            .sig-label{font-size:9px;color:#64748b;text-transform:uppercase;}
            .sig-name{font-size:10px;font-weight:600;}
            .doc-footer{margin-top:14px;text-align:center;font-size:9px;color:#64748b;line-height:1.4;}
            .theme-id{display:none;}
        </style></head><body>
            <span class="theme-id">'.$e($templateId).'</span>
            '.$watermarkHtml.'
            '.$proHeader.'
            '.$titleBand.'
            '.$metaHtml.'
            <table class="items">
                <thead><tr>
                    <th class="c" style="width:6%;">No.</th>
                    <th style="width:28%;">Item Description</th>
                    <th style="width:14%;">Specification</th>
                    <th class="r" style="width:10%;">Qty.</th>
                    <th class="r" style="width:12%;">'.($costPriceIncludesVat ? 'Unit Price' : 'Unit Price (ex-VAT)').'</th>
                    <th class="r" style="width:12%;">V.A.T</th>
                    <th class="r" style="width:14%;">Amount KSh</th>
                </tr></thead>
                <tbody>'.$rows.'</tbody>
                <tfoot><tr>
                    <td colspan="6" class="r" style="font-weight:700;border-top:2px solid '.$accent.';padding-top:6px;">TOTAL :</td>
                    <td class="r" style="font-weight:700;border-top:2px solid '.$accent.';padding-top:6px;color:'.$accent.';">'.$money($total).'</td>
                </tr></tfoot>
            </table>
            <table class="totals">
                <tr><td>Subtotal</td><td class="r">'.$money($subtotal).'</td></tr>
                <tr><td>VAT</td><td class="r">'.$money($vat).'</td></tr>
                <tr class="grand"><td>Total</td><td class="r">'.$money($total).'</td></tr>
            </table>
            '.$notesHtml.'
            <div class="sigs">
                '.$sig('Prepared by', $preparedBy).'
                '.$sig('Checked by', $checkedBy).'
                '.$sig('Authorised by', $authorisedBy).'
            </div>
            <div class="doc-footer">'.$footerHtml.'</div>
        </body></html>';
    }

    /**
     * @param  array<string, mixed>  $branding
     * @param  callable(string): string  $e
     */
    protected function buildProfessionalHeaderHtml(
        array $branding,
        ?Organization $organization,
        ?Branch $branch,
        string $orgPhones,
        array $logoLayout,
        callable $e,
    ): string {
        if (! ($branding['show_header'] ?? false)) {
            return '';
        }

        $display = (string) ($branding['display'] ?? 'name');
        $name = trim((string) ($branding['organization_name'] ?? $organization?->org_name ?? ''));
        $logo = is_string($branding['logo_data_uri'] ?? null) ? $branding['logo_data_uri'] : null;
        $logoSize = match ($logoLayout['size'] ?? 'medium') {
            'small' => ['height' => 72, 'width' => 180],
            'large' => ['height' => 128, 'width' => 280],
            'extra_large' => ['height' => 160, 'width' => 340],
            default => ['height' => 96, 'width' => 220],
        };
        $address = trim((string) ($branch?->branch_address ?? ''))
            ?: trim((string) ($organization?->org_address ?? ''));
        $email = trim((string) ($branch?->branch_email ?? $branch?->email ?? ''))
            ?: trim((string) ($organization?->org_email ?? ''));
        $pin = trim((string) ($branch?->tax_pin ?? $branch?->kra_pin ?? ''))
            ?: trim((string) ($organization?->org_pin ?? ''));

        $showLogo = ($display === 'logo' || $display === 'logo_and_name') && $logo !== null;
        $showName = ($display === 'name' || $display === 'logo_and_name') && $name !== '';

        $left = '<div class="org-block">';
        if ($showName) {
            $left .= '<div class="org-name">'.$e($name).'</div>';
        }
        if ($address !== '') {
            $left .= '<div class="org-line">'.$e($address).'</div>';
        }
        if ($email !== '') {
            $left .= '<div class="org-line">'.$e($email).'</div>';
        }
        if ($orgPhones !== '') {
            $left .= '<div class="org-line">'.$e($orgPhones).'</div>';
        }
        if ($pin !== '') {
            $left .= '<div class="org-line">PIN: '.$e($pin).'</div>';
        }
        $left .= '</div>';

        $logoHtml = $showLogo
            ? '<img style="max-height:'.$logoSize['height'].'px;max-width:'.$logoSize['width'].'px;" src="'
                .$e($logo).'" alt="'.$e($name).'">'
            : '';

        if (! $showName && ! $showLogo && trim(strip_tags($left)) === '') {
            return '';
        }

        if (! $showLogo) {
            return '<div class="pro-header">'.$left.'</div>';
        }

        return match ($logoLayout['position'] ?? 'right') {
            'left' => '<table class="pro-header"><tr><td class="org-logo-cell org-logo-left">'
                .$logoHtml.'</td><td>'.$left.'</td></tr></table>',
            'center' => '<div class="pro-header org-header-centered">'
                .$logoHtml.$left.'</div>',
            default => '<table class="pro-header"><tr><td>'.$left.'</td>'
                .'<td class="org-logo-cell">'.$logoHtml.'</td></tr></table>',
        };
    }

    protected function formatDate(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        try {
            return \Illuminate\Support\Carbon::parse($value)->format('j F Y');
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    /**
     * @return list<string>
     */
    protected function multilineLines(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];

        return array_values(array_filter(array_map(
            static fn ($line) => trim((string) $line),
            $lines,
        ), static fn ($line) => $line !== ''));
    }

    /**
     * @param  array<string, mixed>  $procurement
     */
    protected function orgPhonesLine(
        ?Organization $organization,
        ?Branch $branch,
        array $procurement,
    ): string
    {
        $useOrganizationPhones = filter_var(
            $procurement['use_same_print_phones_for_lpo'] ?? true,
            FILTER_VALIDATE_BOOLEAN,
        );
        $phones = ! $useOrganizationPhones && is_array($procurement['lpo_print_phones'] ?? null)
            ? $procurement['lpo_print_phones']
            : [];
        $organizationPhones = [
            trim((string) ($organization?->primary_tel ?? '')),
            trim((string) ($organization?->secondary_tel ?? '')),
        ];
        $parts = $useOrganizationPhones
            ? $organizationPhones
            : [
                trim((string) ($phones['tel1'] ?? '')),
                trim((string) ($phones['tel2'] ?? '')),
            ];
        if (count(array_filter($parts)) === 0) {
            $parts = $organizationPhones;
        }
        if (count(array_filter($parts)) === 0) {
            $parts[] = trim((string) ($branch?->branch_phone ?? $branch?->phone ?? ''));
        }
        $parts = array_values(array_filter($parts));

        return implode(' · ', array_unique($parts));
    }

    /**
     * @param  array<string, mixed>  $lpo
     * @param  array<string, mixed>  $procurement
     */
    protected function validityDays(array $lpo, array $procurement): int
    {
        if (! empty($lpo['order_date']) && ! empty($lpo['due_date'])) {
            try {
                $start = \Illuminate\Support\Carbon::parse($lpo['order_date'])->startOfDay();
                $end = \Illuminate\Support\Carbon::parse($lpo['due_date'])->startOfDay();
                $days = $start->diffInDays($end, false);
                if ($days > 0) {
                    return $days;
                }
            } catch (\InvalidArgumentException) {
                // Fall back to the configured document validity.
            }
        }

        return max(1, (int) ($procurement['lpo_print_validity_days'] ?? 7));
    }
}
