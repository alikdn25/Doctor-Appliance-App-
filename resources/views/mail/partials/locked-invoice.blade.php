{{-- An invoice locked until it is paid (December 28 task): the same data as the customer's page (DocumentPrint::locked). --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:20px 0 0;font-size:14px;line-height:20px;color:#1f2937;">
    <tr>
        <td colspan="2" style="padding:0 0 12px;">
            <div style="font-size:16px;font-weight:bold;">{{ __('documents.public.locked_heading', ['number' => $locked['number']]) }}</div>
            <div style="color:#6b7280;">{{ $locked['issued_on'] }}</div>
            @foreach ($locked['appliances'] as $appliance)
                <div style="font-weight:bold;">{{ $appliance }}</div>
            @endforeach
            @if ($locked['address'])<div>{{ $locked['address'] }}</div>@endif
        </td>
    </tr>
    @if ($locked['groups'] === [] && $locked['description'])
        <tr><td colspan="2" style="padding:0 0 12px;">{{ $locked['description'] }}</td></tr>
    @endif
    @foreach ($locked['groups'] as $group)
        <tr>
            <td colspan="2" style="padding:10px 0 4px;border-bottom:1px solid #e5e7eb;font-size:13px;font-weight:bold;color:{{ $color }};">{{ $group['title'] }}</td>
        </tr>
        @foreach ($group['items'] as $item)
            <tr>
                <td valign="top" style="padding:8px 12px 8px 0;border-bottom:1px solid #f1f5f9;">
                    <div style="white-space:pre-line;">{{ $item['description'] }}</div>
                    <div style="font-size:12px;color:#6b7280;">{{ __('billing.qty_times_price', ['quantity' => trim($item['quantity'].' '.$item['unit']), 'price' => $item['unit_price']]) }}@if ($item['tax_names'] !== []) · {{ implode(', ', $item['tax_names']) }}@endif</div>
                    @if ($item['warranty'])
                        <div style="font-size:12px;color:#6b7280;">{{ $item['warranty_until'] ? __('billing.warranty_until', ['length' => $item['warranty'], 'date' => $item['warranty_until']]) : __('billing.warranty_line', ['length' => $item['warranty']]) }}</div>
                    @endif
                </td>
                <td valign="top" align="right" style="padding:8px 0;border-bottom:1px solid #f1f5f9;white-space:nowrap;">{{ $item['total'] }}</td>
            </tr>
        @endforeach
    @endforeach
    <tr><td colspan="2" style="height:8px;line-height:8px;font-size:1px;">&nbsp;</td></tr>
    @foreach ([
        [__('billing.subtotal'), $locked['subtotal'], false],
        ...($locked['discount'] ? [[__('billing.discount'), $locked['discount'], false]] : []),
        ...array_map(fn ($tax) => [$tax['label'], $tax['amount'], false], $locked['taxes']),
        [__('billing.total'), $locked['total'], true],
        ...($locked['amount_paid'] ? [[__('invoices.paid'), $locked['amount_paid'], false]] : []),
        [__('invoices.balance'), $locked['amount_due'], true],
    ] as [$label, $value, $strong])
        <tr>
            <td style="padding:3px 12px 3px 0;{{ $strong ? 'font-weight:bold;' : '' }}">{{ $label }}</td>
            <td align="right" style="padding:3px 0;white-space:nowrap;{{ $strong ? 'font-weight:bold;' : '' }}">{{ $value }}</td>
        </tr>
    @endforeach
    @if ($locked['prices_include_tax'])
        <tr><td colspan="2" align="right" style="font-size:12px;color:#6b7280;">{{ __('billing.prices_include_tax') }}</td></tr>
    @endif
    @if (filled($locked['warranty_terms']))
        <tr>
            <td colspan="2" style="padding:12px 0 0;font-size:12px;color:#6b7280;"><strong>{{ __('billing.warranty_terms') }}</strong><br><span style="white-space:pre-line;">{{ $locked['warranty_terms'] }}</span></td>
        </tr>
    @endif
    <tr><td colspan="2" style="padding:12px 0 0;font-size:12px;color:#6b7280;">{{ __('documents.public.locked_note') }}</td></tr>
</table>
