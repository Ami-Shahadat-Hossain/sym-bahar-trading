<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Invoice (Pad) {{ $invoice->invoice_no }}</title>
    @include('partials.print-styles')
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <style>
        @media print {
            @page {
                size: 148mm 210mm;
                margin: 0;
            }

            html,
            body {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            /* In print the fixed A5 box must be released, otherwise the content
               of page 2+ gets clipped by the browser pagination. */
            .page {
                width: 148mm;
                height: auto;
                overflow: visible;
                box-sizing: border-box;
                margin: 0;
                padding: 0;
            }

            .page-break {
                display: block;
                page-break-after: always;
                break-after: page;
                height: 0;
            }

            .no-print {
                display: none !important;
            }
        }

        /* Screen-only A5 box so html2canvas captures each .page at exactly
           A5 proportions. Doesn't affect print output.
           NOTE: min-height (not height) + no overflow:hidden, so an over-long
           page grows instead of being silently cropped. */
        @media screen {
            .page {
                width: 148mm;
                min-height: 210mm;
                box-sizing: border-box;
                margin: 0 auto 20px auto;
                background: #ffffff;
            }

            .page-break {
                display: none;
            }
        }
    </style>
</head>

<body class="format-pad">

    @php
        $allItems = $invoice->items;

        /*
         |--------------------------------------------------------------------------
         | 1) Flatten, keeping the original order. "SL" is a running number for the
         |    whole invoice (never restarts per page / per group).
         |--------------------------------------------------------------------------
         */
        $flatRows = [];
        $serial = 0;
        foreach ($allItems as $item) {
            $serial++;
            $flatRows[] = [
                'serial' => $serial,
                'item' => $item,
                'challan' => trim((string) ($item->challan_no ?? '')),
            ];
        }

        /*
         |--------------------------------------------------------------------------
         | 2) Split into pages
         |--------------------------------------------------------------------------
         */
        $perPage = 15;
        $pageChunks = [];
        $buffer = [];
        foreach ($flatRows as $row) {
            $buffer[] = $row;
            if (count($buffer) === $perPage) {
                $pageChunks[] = $buffer;
                $buffer = [];
            }
        }
        if (!empty($buffer)) {
            $pageChunks[] = $buffer;
        }
        if (empty($pageChunks)) {
            $pageChunks = [[]];
        }

        $totalPages = count($pageChunks);
        $grandQty = $allItems->sum('qty');

        // Distinct units across all items (case-insensitive) for the Grand Total cell
        $uniqueUnits = $allItems
            ->pluck('unit')
            ->filter(fn($u) => $u !== null && $u !== '')
            ->map(fn($u) => trim((string) $u))
            ->filter()
            ->unique(fn($u) => strtoupper($u))
            ->values();
        $unitLabel = $uniqueUnits->isEmpty() ? '' : $uniqueUnits->implode(' / ');

        // Per-unit breakdown as a tooltip when units are mixed
        $qtyByUnit = $allItems->groupBy('unit')->map(fn($g, $u) => (int) $g->sum('qty') . ' ' . $u);
    @endphp

    @foreach ($pageChunks as $pageIdx => $pageItems)
        @php
            $isLastPage = $pageIdx === $totalPages - 1;

            /*
             |------------------------------------------------------------------
             | 3) Group ONLY inside this page.
             |
             | A rowspan must never describe rows that live in another <table>.
             | Grouping globally was the bug: on page 2 the rows that continued a
             | challan from page 1 had `is_first_of_group = false`, so no <td> was
             | printed for the Challan No column -> the row only had 7 cells and
             | every following cell shifted one column to the left.
             |------------------------------------------------------------------
             */
            $rowCount = count($pageItems);
            $pageGroup = [];
            $i = 0;

            while ($i < $rowCount) {
                $challan = $pageItems[$i]['challan'];
                $j = $i + 1;

                // Rows without a challan number are never merged together.
                if ($challan !== '') {
                    while ($j < $rowCount && $pageItems[$j]['challan'] === $challan) {
                        $j++;
                    }
                }

                $span = $j - $i;
                for ($k = $i; $k < $j; $k++) {
                    $pageGroup[$k] = [
                        'challan' => $challan,
                        'span' => $span,
                        'is_first' => $k === $i,
                    ];
                }

                $i = $j;
            }
        @endphp

        <div class="page">
            @include('partials.print-header', ['docTitle' => 'BILL'])

            <div class="doc-meta">
                <div class="meta-item">Invoice No : {{ $invoice->invoice_no }}</div>
                <div class="meta-item right">Date : {{ $invoice->invoice_date->format('d-M-Y') }}</div>
            </div>

            <div class="buyer-block">
                <div class="buyer-left">
                    <div class="company">{{ $invoice->customer->company_name }}</div>
                    <div>{{ $invoice->customer->address }}</div>
                    @if ($invoice->customer->attention)
                        <div class="attention">Attention {{ $invoice->customer->attention }}</div>
                    @endif
                </div>
                <div class="buyer-right">
                    @if ($invoice->customer_name)
                        Buyer Name: {{ $invoice->customer_name }}
                    @endif
                </div>
            </div>

            <table class="items">
                <colgroup>
                    <col style="width: 5.5%;">
                    <col style="width: 21%;">
                    <col style="width: 17%;">
                    <col style="width: 12%;">
                    <col style="width: 7%;">
                    <col style="width: 7%;">
                    <col style="width: 12%;">
                    <col style="width: 18.5%;">
                </colgroup>
                <thead>
                    <tr>
                        <th>SL</th>
                        <th>Item Description</th>
                        <th>Style Name</th>
                        <th>Challan No</th>
                        <th>Qty</th>
                        <th>Unit</th>
                        <th>Rate</th>
                        <th>Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($pageItems as $idx => $row)
                        @php $g = $pageGroup[$idx]; @endphp
                        <tr>
                            <td class="center">{{ $row['serial'] }}</td>
                            <td>{{ $row['item']->item_description }}</td>
                            <td>{{ $row['item']->style_name ?? '' }}</td>

                            {{-- Challan No: emitted once per group, rowspan limited to this page --}}
                            @if ($g['is_first'])
                                <td class="center" rowspan="{{ $g['span'] }}">{{ $g['challan'] }}</td>
                            @endif

                            <td class="center">{{ $row['item']->qty }}</td>
                            <td class="center">{{ $row['item']->unit }}</td>
                            {{-- Rate: up to 9 decimals, trailing zeros trimmed --}}
                            <td class="right">
                                {{ rtrim(rtrim(number_format($row['item']->rate, 9, '.', ''), '0'), '.') ?: '0' }}
                            </td>
                            <td class="right">{{ number_format($row['item']->amount, 2) }}</td>
                        </tr>
                    @empty
                    @endforelse

                    @php $emptyRows = max(0, $perPage - count($pageItems)); @endphp
                    @for ($r = 0; $r < $emptyRows; $r++)
                        <tr>
                            <td class="center">&nbsp;</td>
                            <td>&nbsp;</td>
                            <td>&nbsp;</td>
                            <td>&nbsp;</td>
                            <td>&nbsp;</td>
                            <td>&nbsp;</td>
                            <td>&nbsp;</td>
                            <td>&nbsp;</td>
                        </tr>
                    @endfor

                    @if ($isLastPage)
                        <tr>
                            <td colspan="4" class="center" style="font-weight:400;">Grand Total</td>
                            {{-- Qty --}}
                            <td class="center" title="{{ $qtyByUnit->implode(' + ') }}">
                                {{ $grandQty }}
                            </td>
                            {{-- Unit label (deduped, slash-joined if mixed) --}}
                            <td class="center" title="{{ $uniqueUnits->implode(', ') }}">
                                {{ $unitLabel }}
                            </td>
                            {{-- Rate cell stays empty --}}
                            <td></td>
                            {{-- Amount with currency symbol --}}
                            <td class="right">
                                {{ $invoice->currency_symbol }} {{ number_format($invoice->total_amount, 2) }}
                            </td>
                        </tr>
                    @endif
                </tbody>
            </table>

            @if ($isLastPage)
                <div class="amount-words">
                    Amount In Words : {{ $invoice->amount_in_words }}
                </div>

                {{-- Payment Note --}}
                <div class="amount-words" style="margin-top:3px; font-style:normal;">
                    <strong>Payment Note :</strong> Payment of the invoice value must be made in Bangladeshi Taka Cash
                    or Cheque.
                </div>

                <div class="signature">
                    <div class="line">Authorise Signature</div>
                </div>
            @endif

            <div class="page-number">Page {{ $pageIdx + 1 }} of {{ $totalPages }}</div>

            @include('partials.print-footer')
        </div>

        @if (!$isLastPage)
            <div class="page-break"></div>
        @endif
    @endforeach

    <div class="no-print" style="text-align:center; padding:20px;">
        <button onclick="window.print()"
            style="background:#C8102E; color:#fff; padding:10px 28px; border:none; border-radius:6px; font-size:14px; cursor:pointer;">
            Print (Pad A5)
        </button>
        <button onclick="downloadPadPdf()"
            style="margin-left:10px; background:#059669; color:#fff; padding:10px 28px; border:none; border-radius:6px; font-size:14px; cursor:pointer;">
            Download PDF
        </button>
        <a href="{{ route('invoices.print-a4', $invoice) }}"
            style="margin-left:10px; background:#1e293b; color:#fff; padding:10px 28px; border-radius:6px; font-size:14px; text-decoration:none;">
            Print (A4)
        </a>
        <a href="{{ route('invoices.index') }}"
            style="margin-left:10px; background:#e2e8f0; color:#1e293b; padding:10px 28px; border-radius:6px; font-size:14px; text-decoration:none; display:inline-block;">
            ← Back to Invoice List
        </a>
    </div>

    <script>
        async function downloadPadPdf() {
            const noPrintEls = document.querySelectorAll('.no-print');
            noPrintEls.forEach(el => el.style.display = 'none');

            try {
                // Make sure webfonts are ready before rasterising, otherwise the
                // text metrics shift between pages.
                if (document.fonts && document.fonts.ready) {
                    await document.fonts.ready;
                }

                const pages = document.querySelectorAll('.page');
                const {
                    jsPDF
                } = window.jspdf;

                // A5 portrait: 148mm x 210mm
                const pdf = new jsPDF({
                    unit: 'mm',
                    format: [148, 210],
                    orientation: 'portrait'
                });
                const pdfW = pdf.internal.pageSize.getWidth(); // 148
                const pdfH = pdf.internal.pageSize.getHeight(); // 210

                for (let i = 0; i < pages.length; i++) {
                    const canvas = await html2canvas(pages[i], {
                        scale: 2,
                        useCORS: true,
                        backgroundColor: '#ffffff',
                        logging: false,
                        scrollX: 0,
                        scrollY: 0
                    });

                    if (i > 0) pdf.addPage([148, 210], 'portrait');

                    // Fit the whole rendered page inside the A5 sheet instead of
                    // stretching/clipping it.  A5 pages come out 1:1, a page that
                    // overflowed is scaled down (never cropped).
                    const ratio = Math.min(pdfW / canvas.width, pdfH / canvas.height);
                    const w = canvas.width * ratio;
                    const h = canvas.height * ratio;
                    const x = (pdfW - w) / 2;
                    const y = 0;

                    pdf.addImage(canvas.toDataURL('image/jpeg', 0.98), 'JPEG', x, y, w, h);
                }

                pdf.save('{{ $invoice->invoice_no }}-pad.pdf');
            } finally {
                noPrintEls.forEach(el => el.style.display = '');
            }
        }
    </script>

</body>

</html>
