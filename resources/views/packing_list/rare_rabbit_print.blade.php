<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rare Rabbit Packing List</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 8px;
            padding: 6px;
            font-size: 9px;
            line-height: 1.25;
            color: #000;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            border: 1px solid #000;
            padding: 3px 4px;
            text-align: center;
            font-size: 9px;
        }

        th {
            background-color: #fff;
            font-weight: bold;
        }

        .title-banner {
            border: 1px solid #000;
            background-color: #fff;
            text-align: center;
            font-weight: bold;
            font-size: 12px;
            padding: 5px;
            margin-bottom: 6px;
            letter-spacing: 0.5px;
        }

        .excel-header-table td {
            border: 1px solid #000;
            text-align: left;
            padding: 3px 6px;
            vertical-align: top;
            font-size: 9px;
        }

        .excel-header-table td.lbl {
            font-weight: bold;
            background-color: #fff;
            width: 15%;
            white-space: nowrap;
        }

        .excel-header-table td.val {
            width: 35%;
        }

        .no-border-wrap td.wrap-cell {
            border: none;
            padding: 0;
            vertical-align: top;
        }

        .summary-table {
            border-collapse: collapse;
        }

        .summary-table th,
        .summary-table td {
            border: 1px solid #000;
            font-size: 8.5px;
            padding: 3px 4px;
        }

        .totals-row td {
            font-weight: bold;
            background-color: #fff;
        }

        .totals-box {
            width: 100%;
            border-collapse: collapse;
        }

        .totals-box td {
            border: 1px solid #000;
            padding: 3px 6px;
            font-size: 9px;
        }

        .totals-box td.label {
            font-weight: bold;
            text-align: left;
            background-color: #fff;
            width: 45%;
        }

        .totals-box td.value {
            text-align: right;
            font-weight: bold;
            width: 35%;
        }

        .totals-box td.unit {
            text-align: left;
            width: 20%;
        }

        @media print {
            @page {
                size: A4 landscape;
                margin: 8mm 5mm 8mm 5mm !important;
            }
            body {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>

<body onLoad="window.print()">

    @php
    $articleInfo = json_decode($packing_list->po->article_info ?? '{}', true) ?: [];
    $channel = $articleInfo['channel'] ?? '';
    $warehouseCity = $articleInfo['warehouse_city_name'] ?? '';
    $categoryStyleColor = trim($channel . ($channel && $warehouseCity ? '-' : '') . $warehouseCity);
    $brandDisplay = !empty($articleInfo['brand']) ? $articleInfo['brand'] : 'RR';
    $channelDisplay = !empty($articleInfo['brand_channel']) ? $articleInfo['brand_channel'] : $categoryStyleColor;
    $firstTableRow = isset($tableData['rows'][0]) ? $tableData['rows'][0] : [];
    $headerCategory = !empty($firstTableRow['category']) ? $firstTableRow['category'] : ($articleInfo['category'] ?? '');
    $headerStyle = !empty($firstTableRow['style']) ? $firstTableRow['style'] : ($styleDescriptionsDisplay ?: '');
    @endphp

    <div class="title-banner">SUMMARY PACKING LIST</div>

    <!-- Excel-style Header Information: 4 separate tables (2x2) -->
    <table class="no-border-wrap" style="margin-bottom: 6px;">
        <tr>
            <!-- Top-Left: Brand / Category / Style -->
            <td class="wrap-cell" style="width: 48%; padding-right: 10px;">
                <table class="excel-header-table">
                    <tr>
                        <td class="lbl" style="width: 28%;">BRAND</td>
                        <td class="val"><strong>{{ $brandDisplay }}</strong></td>
                    </tr>
                    <tr>
                        <td class="lbl" style="width: 28%;">CATEGORY</td>
                        <td class="val">{{ $headerCategory }}</td>
                    </tr>
                    <tr>
                        <td class="lbl" style="width: 28%;">STYLE</td>
                        <td class="val">{{ $headerStyle }}</td>
                    </tr>
                </table>
            </td>
            <!-- Top-Right: Invoice No / Date -->
            <td class="wrap-cell" style="width: 52%;">
                <table class="excel-header-table">
                    <tr>
                        <td class="lbl" style="width: 28%;">INVOICE NO</td>
                        <td class="val"><strong>{{ $invoiceNo ?? '' }}</strong></td>
                    </tr>
                    <tr>
                        <td class="lbl" style="width: 28%;">DATE</td>
                        <td class="val">{{ $invoiceDate ?? '' }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="no-border-wrap" style="margin-bottom: 8px;">
        <tr>
            <!-- Bottom-Left: Buyer Address & Channel -->
            <td class="wrap-cell" style="width: 48%; padding-right: 10px;">
                <table class="excel-header-table">
                    <tr>
                        <td class="lbl" style="width: 28%;">BUYER ADDRESS</td>
                        <td class="val">
                            <strong>{{ $packing_list->po->vendor_customer_name }}</strong><br>
                            {{ $packing_list->po->vendor_del_adr }}<br>
                            <strong>GSTIN:</strong> {{ $packing_list->po->vendor_gst }}
                        </td>
                    </tr>
                    <tr>
                        <td class="lbl" style="width: 28%;">CHANNEL</td>
                        <td class="val"><strong>{{ $channelDisplay }}</strong></td>
                    </tr>
                </table>
            </td>
            <!-- Bottom-Right: Order No / Vendor Details -->
            <td class="wrap-cell" style="width: 52%;">
                <table class="excel-header-table">
                    <tr>
                        <td class="lbl" style="width: 28%;">ORDER NO</td>
                        <td class="val"><strong>{{ $poNum }}</strong></td>
                    </tr>
                    <tr>
                        <td class="lbl" style="width: 28%;">VENDOR NAME</td>
                        <td class="val">{{ $articleInfo['vendor_name'] ?? '' }}</td>
                    </tr>
                    <tr>
                        <td class="lbl" style="width: 28%;">VENDOR ADDRESS</td>
                        <td class="val">{{ $packing_list->po->vendor_com_adr }}</td>
                    </tr>
                    <tr>
                        <td class="lbl" style="width: 28%;">VENDOR GSTIN</td>
                        <td class="val">{{ $packing_list->po->vendor_gst }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <!-- Garment Weight Table (above the size/carton table) -->
    <table class="summary-table" style="margin-bottom: 8px; width: 65%; margin-left: auto; margin-right: auto;">
        <thead>
            <tr>
                <th>GARMENT WEIGHT GRMS</th>
                @foreach($all_sizes as $size)
                <th>{{ $size }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>&nbsp;</td>
                @foreach($all_sizes as $size)
                <td>{{ isset($garmentWeights[$size]) ? (float) $garmentWeights[$size] : '' }}</td>
                @endforeach
            </tr>
        </tbody>
    </table>

    <!-- Main Carton Table -->
    @if(isset($tableData) && $tableData)
    <table>
        <thead>
            <tr>
                <th colspan="2">Carton #</th>
                <th rowspan="2">NO.OF<br>CARTON</th>
                <th rowspan="2">STYLE CODE</th>
                <th rowspan="2">CATEGORY</th>
                <th rowspan="2">STYLE</th>
                <th rowspan="2">COLOUR</th>
                <th rowspan="2">PALLETE</th>
                <th colspan="{{ count($tableData['sizeOrder']) }}">SIZE WISE QTY</th>
                <th rowspan="2">TOTAL PCS<br>PER CTN</th>
                <th rowspan="2">TOTAL<br>PCS</th>
                <th rowspan="2">CARTON<br>DIMENSIONS(CM)</th>
                <th rowspan="2">NET WT<br>(per ctn)</th>
                <th rowspan="2">GRS WT<br>(per ctn)</th>
            </tr>
            <tr>
                <th>From</th>
                <th>To</th>
                @foreach($tableData['sizeOrder'] as $size)
                <th>{{ $size }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($tableData['rows'] as $row)
            <tr>
                <td>{{ $row['ctn_first'] }}</td>
                <td>{{ $row['ctn_last'] }}</td>
                <td>{{ $row['ttl_ctn'] }}</td>
                <td>{{ $row['style_code'] ?? $row['article_number'] ?? '' }}</td>
                <td>{{ $row['category'] ?? '' }}</td>
                <td>{{ $row['style'] ?? '' }}</td>
                <td>{{ $row['color'] }}</td>
                <td>{{ $row['pallete'] ?? '' }}</td>
                @foreach($tableData['sizeOrder'] as $size)
                <td>{{ ($row['per_size'][$size] ?? 0) > 0 ? $row['per_size'][$size] : '' }}</td>
                @endforeach
                <td>{{ $row['per_ctn'] }}</td>
                <td>{{ $row['total'] }}</td>
                <td>{{ $row['ctn_dim'] }}</td>
                <td>{{ $row['net_wt_per'] }}</td>
                <td>{{ $row['grs_wt_per'] }}</td>
            </tr>
            @endforeach

            <tr class="totals-row">
                <td colspan="2">TOTAL</td>
                <td>{{ $totalCtn }}</td>
                <td></td>
                <td></td>
                <td></td>
                <td></td>
                <td></td>
                @foreach($tableData['sizeOrder'] as $size)
                <td>{{ ($tableData['totals']['per_size'][$size] ?? 0) > 0 ? $tableData['totals']['per_size'][$size] : '' }}</td>
                @endforeach
                <td></td>
                <td>{{ $tableData['totals']['total_pieces'] ?? '' }}</td>
                <td></td>
                <td>{{ round($totalNetWeight, 2) }}</td>
                <td>{{ round($totalGrossWeight, 2) }}</td>
            </tr>
        </tbody>
    </table>
    @endif

    <!-- Order vs Packed Summary -->
    <table class="summary-table" style="margin-top: 10px;">
        <thead>
            <tr>
                <th colspan="{{ 1 + $all_sizes->count() + 1 }}">SUMMARY</th>
            </tr>
            <tr>
                <th>CATEGORY-STYLE+COLOR</th>
                <th colspan="{{ $all_sizes->count() + 1 }}">{{ $channelDisplay }}</th>
            </tr>
            <tr>
                <th>{{ $headerStyle }}</th>
                @foreach($all_sizes as $size)
                <th>{{ $size }}</th>
                @endforeach
                <th>TOTAL</th>
            </tr>
        </thead>
        <tbody>
            @php $orderTotal = 0; $packedTotal = 0; $shortTotal = 0; @endphp
            <tr>
                <td style="text-align: left; font-weight: bold;">ORDER QTY</td>
                @foreach($all_sizes as $size)
                @php $q = $ordered_quantities->get($size, 0); $orderTotal += $q; @endphp
                <td>{{ $q }}</td>
                @endforeach
                <td><strong>{{ $orderTotal }}</strong></td>
            </tr>
            <tr>
                <td style="text-align: left; font-weight: bold;">PACKED QTY</td>
                @foreach($all_sizes as $size)
                @php $q = $packed_quantities->get($size, 0); $packedTotal += $q; @endphp
                <td>{{ $q }}</td>
                @endforeach
                <td><strong>{{ $packedTotal }}</strong></td>
            </tr>
            <tr>
                <td style="text-align: left; font-weight: bold;">SHORTAGE/EXCESS QTY</td>
                @foreach($all_sizes as $size)
                @php $b = $balances->get($size, 0); $shortTotal += $b; @endphp
                <td>{{ $b }}</td>
                @endforeach
                <td><strong>{{ $shortTotal }}</strong></td>
            </tr>
            <tr>
                <td style="text-align: left; font-weight: bold;">SHORTAGE/EXCESS %</td>
                @foreach($all_sizes as $size)
                @php $ordered = $ordered_quantities->get($size, 0); $pct = $percentages->get($size, 0); @endphp
                <td>{{ $ordered > 0 ? $pct . '%' : '#DIV/0!' }}</td>
                @endforeach
                <td><strong>{{ $orderTotal > 0 ? round(($packedTotal / $orderTotal) * 100, 2) . '%' : '#DIV/0!' }}</strong></td>
            </tr>
        </tbody>
    </table>

    <!-- Totals Summary Box -->
    <table class="totals-box" style="width: 38%; margin-top: 10px;">
        <tr>
            <td class="label">TOTAL CTNS</td>
            <td class="value">{{ $totalCtn }}</td>
            <td class="unit">CTNS</td>
        </tr>
        <tr>
            <td class="label">TOTAL PCS</td>
            <td class="value">{{ $tableData['totals']['total_pieces'] ?? '' }}</td>
            <td class="unit">PCS</td>
        </tr>
        <tr>
            <td class="label">TOTAL NT WT</td>
            <td class="value">{{ round($totalNetWeight, 2) }}</td>
            <td class="unit">KGS</td>
        </tr>
        <tr>
            <td class="label">TOTAL GR WT</td>
            <td class="value">{{ round($totalGrossWeight, 2) }}</td>
            <td class="unit">KGS</td>
        </tr>
        <tr>
            <td class="label">CTNS SIZE</td>
            <td class="value">{{ $ctnDimDisplay }}</td>
            <td class="unit">CMS</td>
        </tr>
        <tr>
            <td class="label">TOTAL CBM</td>
            <td class="value">{{ $totalCbm ? round($totalCbm, 3) : '' }}</td>
            <td class="unit">CBM</td>
        </tr>
    </table>

</body>

</html>
