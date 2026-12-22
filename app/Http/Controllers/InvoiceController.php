<?php

namespace App\Http\Controllers;

use App\Http\Controllers\BaseController;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\VendorMaster;
use App\Models\PoMaster;
use App\Models\PoItems;
use App\Models\PoSizes;
use App\Models\PoDmartSizes;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\PackingListMaster;
use App\Models\PackingListItem;
use App\Models\PackingListConfigItem;
use App\Models\InvoiceStatusMaster;
use App\Models\InvoiceMaster;
use App\Models\StateMaster;
use App\Models\TransportMaster;
use App\Models\BusinessSettingMaster;
use App\Models\InvoiceHistoryMaster;
use Yajra\DataTables\Facades\DataTables;

class InvoiceController extends BaseController
{
    protected $isSuperAdmin;

    public function __construct()
    {
        parent::__construct();
        $this->isSuperAdmin = request()->attributes->get('isSuperAdmin', false);
        $this->middleware('auth');

        if (!$this->isSuperAdmin) {
        }
    }

    public function genrate()
    {
        $page_data = [
            'page_title' => "Genrate Invoice",
            'page_main_title' => "Genrate Invoice",
            'page_child_title' => "Genrate Invoice",
            'isSuperAdmin' => $this->isSuperAdmin,
            'vendors' => VendorMaster::where('status', 0)->get(),
        ];


        return view('invoice.genrate', $page_data);
    }

    public function get_complete_vendor_packing_list(Request $request)
    {
        $packingLists = PackingListMaster::with('vendor', 'po')
            ->where('vendor_id', $request->vendor_id)
            ->where('status', 0)
            ->where('pack_status', 1)
            ->get(['id', 'po_id', 'pack_ref_no', 'vendor_id', 'po_no']);

        if ($packingLists->isEmpty()) {
            return response()->json(['error' => 'No completed packing lists available for this vendor'], 404);
        }

        $transformedPackingLists = $packingLists->map(function ($packingList) {
            return [
                'id' => $packingList->po_id,
                'po_num' => $packingList->po_no,
                'po_ref_num' => $packingList->po->po_ref_num ?? 'N/A',
                'po_job_num' => $packingList->po->po_job_num ?? 'N/A',
                'vendor_name' => $packingList->vendor->name ?? 'N/A',
                'pack_ref_no' => $packingList->pack_ref_no
            ];
        });

        return response()->json($transformedPackingLists);
    }

    public function get_packging_list(Request $request)
    {
        $poId = $request->id;
        $vendor_id = $request->vendor_id;

        if ($vendor_id == 2) {
            // For vendor ID 2, group by country and show country information
            $packed_lists = DB::table('packing_list_items as pli')
                ->join('packing_list_masters as plm', 'pli.packing_list_id', '=', 'plm.id')
                ->select(
                    'pli.packing_list_id as id',
                    'plm.pack_ref_no',
                    'pli.country',
                    DB::raw('MIN(pli.created_at) as created_at'),
                    DB::raw('MIN(pli.color) as color'),
                    DB::raw('COUNT(DISTINCT pli.carton_name) as carton_count')
                )
                ->where('plm.po_id', $poId)
                ->where('plm.pack_status', 1)
                ->where('plm.vendor_id', $vendor_id)
                ->where('pli.status', '!=', 2)
                ->where('plm.status', '!=', 2)
                ->groupBy('pli.packing_list_id', 'plm.pack_ref_no', 'pli.country')
                ->get();
        } else {
            // For other vendors, use existing logic
            $packed_lists = DB::table('packing_list_items as pli')
                ->join('packing_list_masters as plm', 'pli.packing_list_id', '=', 'plm.id')
                ->select(
                    'pli.packing_list_id as id',
                    'plm.pack_ref_no',
                    DB::raw('MIN(pli.created_at) as created_at'),
                    DB::raw('MIN(pli.color) as color'),
                    DB::raw('COUNT(DISTINCT pli.carton_name) as carton_count'),
                    DB::raw('NULL as country')
                )
                ->where('plm.po_id', $poId)
                ->where('plm.pack_status', 1)
                ->where('pli.status', '!=', 2)
                ->where('plm.status', '!=', 2)
                ->groupBy('pli.packing_list_id', 'plm.pack_ref_no')
                ->get();
        }

        if ($packed_lists->isEmpty()) {
            return response()->json(['error' => 'Not found'], 404);
        }


        return view('invoice.packing_details', compact(
            'packed_lists',
            'poId',
            'vendor_id'
        ));
    }

    public function check_duplicate_invoice(Request $request)
    {
        $invoiceNo = $request->invoice_no;
        $currentId = $request->current_id ?? null;

        $query = InvoiceMaster::where('ref_no', $invoiceNo)
            ->where('status', '!=', 2);

        // Exclude current invoice if ID is provided (for updates)
        if ($currentId) {
            $query->where('id', '!=', $currentId);
        }

        $exists = $query->exists();

        return response()->json([
            'exists' => $exists,
            'message' => $exists ? 'Invoice number already exists' : 'Invoice number is available'
        ]);
    }

    /**
     * Rename ref_no on soft-deleted invoices (status = 2) so the number can be reused
     * even if the database has a unique index on ref_no.
     */
    private function releaseDeletedInvoiceRefNo(string $refNo): void
    {
        $deletedInvoices = InvoiceMaster::where('ref_no', $refNo)
            ->where('status', 2)
            ->get(['id', 'ref_no']);

        foreach ($deletedInvoices as $deleted) {
            $suffix = '_del_' . $deleted->id;
            $maxBaseLen = max(1, 100 - strlen($suffix));
            $deleted->ref_no = substr($deleted->ref_no, 0, $maxBaseLen) . $suffix;
            $deleted->save();
        }
    }

    public function store_invoice(Request $request)
    {
        $data = $request->validate([
            'selectedpackids'    => 'required|array|min:1',
            'selectedpackids.*'  => 'integer|exists:packing_list_masters,id',
            'selected_po'        => 'required|integer|exists:po_masters,id',
            'selected_vendor_id' => 'required|integer|exists:vendor_master,id',
            'invoice_no'         => [
                'required',
                'string',
                'max:100',
                Rule::unique('invoice_masters', 'ref_no')->where(function ($query) {
                    return $query->where('status', '!=', 2);
                }),
            ],
            'invoice_date'       => 'required|date',
            'gst'                => 'required|numeric|min:0|max:100',
            'country'            => 'nullable|string|max:100', // Add country validation
        ]);

        // For vendor ID 2, validate that all selected packing lists have the same country
        if ($data['selected_vendor_id'] == 2) {
            $countries = PackingListItem::whereIn('packing_list_id', $data['selectedpackids'])
                ->distinct()
                ->pluck('country')
                ->filter()
                ->unique();

            if ($countries->count() > 1) {
                return response()->json([
                    'success' => false,
                    'error' => 'All selected packing lists must be from the same country for this vendor.',
                ], 422);
            }

            // Get the country for the invoice
            $invoiceCountry = $countries->first();
        } else {
            $invoiceCountry = null;
        }

        try {
            $this->releaseDeletedInvoiceRefNo($data['invoice_no']);

            $invoice = InvoiceMaster::create([
                'ref_no'            => $data['invoice_no'],
                'inv_date'          => $data['invoice_date'],
                'gst'               => $data['gst'],
                'bill_to_details'   => '',
                'ship_to_details'   => '',
                'po_id'             => $data['selected_po'],
                'pack_ids'          => implode(',', $data['selectedpackids']),
                'vendor_id'         => $data['selected_vendor_id'],
                'country'           => $invoiceCountry, // Store country in invoice
                'invoice_status_id' => 1,
                'created_by'        => auth()->id(),
                'created_at'        => now(),
            ]);

            InvoiceHistoryMaster::create([
                'invoice_id'        => $invoice->id,
                'invoice_status_id' => 1,
                'created_at'        => now(),
                'created_by'        => auth()->id(),
            ]);

            PackingListMaster::whereIn('id', $data['selectedpackids'])
                ->update(['pack_status' => 2]);

            $invoiceData = $this->getInvoicePreviewData($invoice->id);

            return response()->json([
                'success' => true,
                'message' => "Invoice {$invoice->ref_no} saved successfully.",
                'invoice_data' => $invoiceData
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->errorInfo[1] == 1062) {
                return response()->json([
                    'success' => false,
                    'error' => 'Invoice number already exists. Please use a different invoice number.',
                    'duplicate' => true
                ], 422);
            }

            return response()->json([
                'success' => false,
                'error' => 'Failed to save invoice: ' . $e->getMessage()
            ], 500);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to save invoice: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Extract description, style, HSN code, UOM, and base unit price for D-Mart (vendor_id = 8).
     */
    private function getDmartItemMeta($po_details, array $articleInfo): array
    {
        $dmartRow = PoDmartSizes::where('po_id', $po_details->id)->first();
        $firstPoItem = $articleInfo['po_items'][0] ?? [];

        $rawDesc = $dmartRow->article_description ?? ($firstPoItem['description'] ?? '');
        // Strip trailing size/price/HSN suffix such as " SXL@299CN[HSN Code:61099090] ..."
        $cleanDesc = preg_replace('/\s+\S+@.*$/', '', $rawDesc);
        $cleanDesc = preg_replace('/\s*\[HSN Code:.*$/i', '', $cleanDesc);
        $cleanDesc = trim($cleanDesc) ?: trim($rawDesc);

        $hsnCode = $dmartRow->hsn_code ?? ($firstPoItem['hsn'] ?? '');

        $unitPrice = floatval($po_details->po_unit_price ?? 0);
        if ($unitPrice <= 0) {
            $unitPrice = floatval($firstPoItem['net_price'] ?? ($firstPoItem['b_price'] ?? 0));
        }

        return [
            'description' => $cleanDesc,
            'style'       => $cleanDesc,
            'hsn_code'    => $hsnCode,
            'unit_price'  => $unitPrice,
            'uom'         => 'PCS',
        ];
    }

    /**
     * Extract description, style, HSN code, UOM, and unit price for Rare Rabbit (vendor_id = 9).
     */
    private function getRareRabbitItemMeta($po_details, array $articleInfo, $itm): array
    {
        $brand = trim($articleInfo['brand'] ?? '');
        $itemStyle = trim($itm->product_character ?? '');

        $description = trim($brand . ($brand && $itemStyle ? ' ' : '') . $itemStyle);
        if ($description === '') {
            $description = trim($itm->content ?? '');
        }

        $styleCode = !empty($itm->style_description)
            ? trim($itm->style_description)
            : ($itm->article_number ?? '');

        $unitPrice = floatval($itm->unit_price ?? 0);
        if ($unitPrice <= 0) {
            $unitPrice = floatval($po_details->po_unit_price ?? 0);
        }

        return [
            'description' => $description,
            'style'       => $styleCode,
            'hsn_code'    => $itm->hsn_code ?? '',
            'unit_price'  => $unitPrice,
            'uom'         => $itm->uom ?? 'PCS',
        ];
    }

    /**
     * Sort a collection of grouped packing list items by PackingListConfigItem.position,
     * falling back to standard apparel/numeric/natural size order on ties or missing positions.
     */
    private function sortPackedItemsBySize($packedItems, int $poId = 0)
    {
        $configPositions = [];
        if ($poId > 0) {
            $configs = PackingListConfigItem::where('po_id', $poId)
                ->where('status', 0)
                ->whereNotNull('position')
                ->orderBy('position', 'asc')
                ->get(['size', 'position']);

            foreach ($configs as $cfg) {
                $key = strtoupper(trim((string) $cfg->size));
                $pos = (int) $cfg->position;
                if (!isset($configPositions[$key]) || $pos < $configPositions[$key]) {
                    $configPositions[$key] = $pos;
                }
            }
        }

        $standardSizes = ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '2XL', 'XXXL', '3XL', '4XL', '5XL', '6XL'];
        $standardRank = array_flip($standardSizes);

        $getStandardRank = function ($size) use ($standardRank) {
            $key = strtoupper(trim((string) $size));
            if (isset($standardRank[$key])) {
                return $standardRank[$key];
            }
            if (is_numeric($key)) {
                return 1000 + (float) $key;
            }
            return PHP_INT_MAX;
        };

        return $packedItems->sort(function ($a, $b) use ($configPositions, $getStandardRank) {
            $sizeA = (string) ($a->size ?? '');
            $sizeB = (string) ($b->size ?? '');
            $keyA = strtoupper(trim($sizeA));
            $keyB = strtoupper(trim($sizeB));

            $posA = $configPositions[$keyA] ?? PHP_INT_MAX;
            $posB = $configPositions[$keyB] ?? PHP_INT_MAX;
            if ($posA !== $posB) {
                return $posA <=> $posB;
            }

            $rankA = $getStandardRank($sizeA);
            $rankB = $getStandardRank($sizeB);
            if ($rankA !== $rankB) {
                return $rankA <=> $rankB;
            }

            return strnatcasecmp($sizeA, $sizeB);
        })->values();
    }

    private function getInvoicePreviewData($invoiceId)
    {
        $invoice = InvoiceMaster::with(['po.vendor'])->findOrFail($invoiceId);
        $po_details = $invoice->po;
        $vendor = $po_details->vendor;

        // Get packing list IDs for this invoice
        $packIds = explode(',', $invoice->pack_ids);

        // Get invoice GST rate
        $invoiceGstRate = floatval($invoice->gst);

        // Group items by size, aggregate all colors, sum quantities
        $packedItems = PackingListItem::whereIn('packing_list_id', $packIds)
            ->select([
                'size',
                DB::raw('GROUP_CONCAT(DISTINCT color ORDER BY color SEPARATOR ", ") AS colors'),
                DB::raw('SUM(quantity) AS total_quantity'),
                DB::raw('COUNT(DISTINCT carton_name) AS carton_counts'),
            ])
            ->groupBy('size')
            ->get();

        $packedItems = $this->sortPackedItemsBySize($packedItems, (int) $po_details->id);

        // Build invoice line items array
        $items = [];
        $poUnitPrice = floatval($po_details->vcp);
        $articleInfo = json_decode($po_details->article_info, true) ?: [];

        foreach ($packedItems as $pi) {
            $description = $style = $hsn_code = '';
            $uom = 'PCS';
            $unit_price = $poUnitPrice;

            // Choose a representative color for lookups
            $colors = explode(',', $pi->colors);
            $firstColor = trim($colors[0]);

            // Fetch PoItems by representative color & size
            $itm = PoItems::where('po_id', $po_details->id)
                ->where('size', $pi->size)
                ->where('color', $firstColor)
                ->first();

            // Use invoice GST rate instead of item-specific rates
            $gstRate = $invoiceGstRate;

            switch ($vendor->id) {
                case 1:
                case 5:
                case 6:
                    $description = $articleInfo['Article description'] ?? '';
                    $style = $articleInfo['ARTICLE'] ?? '';
                    if ($itm) {
                        $hsn_code = $itm->hsn_code;
                        $uom = $itm->uom;
                    }
                    break;

                case 4:
                    $poSize = PoSizes::where('po_id', $po_details->id)
                        ->where('size', $pi->size)
                        ->where('color', $firstColor)
                        ->first();
                    if ($poSize) {
                        $unit_price = $poSize->unit_price ?: $unit_price;
                        $hsn_code = $poSize->hsn_code ?? '';
                        $uom = $poSize->uom ?? 'PCS';
                    }
                    if ($itm) {
                        $unit_price = $unit_price ?: floatval($itm->unit_price);
                        $hsn_code = $hsn_code ?: $itm->hsn_code;
                        $uom = $uom ?: $itm->uom;
                        $description = $itm->part_description ?? '';
                        $style = $itm->article_number ?? '';
                    }
                    break;

                case 2:
                case 3:
                    if ($itm) {
                        $unit_price = floatval($itm->unit_price ?? 0);
                        $hsn_code = $itm->hsn_code ?? '';
                        $uom = $itm->uom ?? 'PCS';
                        if ($vendor->id === 2) {
                            $description = $itm->type;
                            $style = $itm->article_number;
                        } else {
                            $description = $itm->style_description;
                            $style = $itm->article_number;
                        }
                    }
                    break;

                case 8:
                    $dmartMeta = $this->getDmartItemMeta($po_details, $articleInfo);
                    $description = $dmartMeta['description'];
                    $style = $dmartMeta['style'];
                    $hsn_code = $dmartMeta['hsn_code'];
                    $uom = $dmartMeta['uom'];
                    $unit_price = $dmartMeta['unit_price'];
                    break;

                case 9:
                    $rrMeta = $this->getRareRabbitItemMeta($po_details, $articleInfo, $itm);
                    $description = $rrMeta['description'];
                    $style = $rrMeta['style'];
                    $hsn_code = $rrMeta['hsn_code'];
                    $uom = $rrMeta['uom'];
                    $unit_price = $rrMeta['unit_price'];
                    break;

                default:
                    $description = $articleInfo['Article description'] ?? '';
                    $style = $articleInfo['ARTICLE'] ?? '';
                    break;
            }

            // Fallback hsn_code
            if (empty($hsn_code) && $itm) {
                $hsn_code = $itm->hsn_code;
                $uom = $itm->uom;
            }

            // Compute amounts
            $amount = $pi->total_quantity * $unit_price;
            $discountPct = $vendor->discount ?? 0;
            $discountAmount = ($amount * $discountPct) / 100;
            $taxableValue = $amount - $discountAmount;
            $gstAmount = ($taxableValue * $gstRate) / 100;

            $items[] = [
                'description' => $description,
                'hsn_code' => $hsn_code,
                'style' => $style,
                'colors' => $pi->colors,
                'total_cartons' => $pi->carton_counts,
                'unit' => $uom,
                'size' => $pi->size,
                'qty' => $pi->total_quantity,
                'rate' => $unit_price,
                'amount' => $amount,
                'discount' => $discountAmount,
                'taxable_value' => $taxableValue,
                'gst_rate' => $gstRate,
                'gst_amount' => $gstAmount,
            ];
        }

        return [
            'invoice' => [
                'ref_no' => $invoice->ref_no,
                'inv_date' => $invoice->inv_date,
                'gst_rate' => $invoiceGstRate,
            ],
            'po_details' => $po_details,
            'vendor' => $vendor,
            'items' => $items
        ];
    }

    public function generateInvoice(Request $request)
    {
        // Load invoice with PO → vendor → state
        $invoice = InvoiceMaster::with(['po.vendor.state'])->findOrFail($request->id);
        $po_details = $invoice->po;
        $vendor = $po_details->vendor;
        $state = $vendor->state;

        // Business settings
        $businessSettings = BusinessSettingMaster::whereIn('name', [
            'nsme_register_no',
            'nsme_register_date',
            'nsme_type',
            'nsme_sector',
            'business_pan_no',
            'business_gst_no'
        ])->pluck('value', 'name')->toArray();

        // All packing‑list IDs for this invoice
        $packIds = explode(',', $invoice->pack_ids);

        // Carton counts _per_ packing list
        $packCartonCounts = PackingListItem::whereIn('packing_list_id', $packIds)
            ->select('packing_list_id', DB::raw('COUNT(DISTINCT carton_name) AS carton_count'))
            ->groupBy('packing_list_id')
            ->pluck('carton_count', 'packing_list_id')
            ->toArray();

        // Grand total cartons across all packing lists
        $totalCartonsInInvoice = array_sum($packCartonCounts);

        // Get invoice GST rate
        $invoiceGstRate = floatval($invoice->gst);

        // Build invoice line‑items array
        $items = [];
        $poUnitPrice = floatval($po_details->vcp);
        $articleInfo = json_decode($po_details->article_info, true) ?: [];

        // Special handling for vendor ID 7
        if ($vendor->id === 7) {
            // Group by location and size only, aggregate colors, sum quantities
            $packedItems = PackingListItem::whereIn('packing_list_id', $packIds)
                ->join('po_items', 'packing_list_items.po_item_id', '=', 'po_items.id')
                ->select([
                    'po_items.location',
                    'packing_list_items.size',
                    DB::raw('GROUP_CONCAT(DISTINCT packing_list_items.color ORDER BY packing_list_items.color SEPARATOR ", ") AS colors'),
                    DB::raw('SUM(packing_list_items.quantity) AS total_quantity'),
                    DB::raw('COUNT(DISTINCT packing_list_items.carton_name) AS carton_counts'),
                ])
                ->groupBy('po_items.location', 'packing_list_items.size')
                ->get();

            foreach ($packedItems as $pi) {
                // Get first color for lookups
                $colors = explode(',', $pi->colors);
                $firstColor = trim($colors[0]);

                // Fetch po_items data by location, size, and representative color
                $poItem = PoItems::where('po_id', $po_details->id)
                    ->where('location', $pi->location)
                    ->where('size', $pi->size)
                    ->where('color', $firstColor)
                    ->first();

                $description = $poItem->style_description ?? '';
                $hsn_code = $poItem->hsn_code ?? '';
                $style = $poItem->article_number ?? '';
                $location = $pi->location ?? '';
                $uom = $poItem->uom ?? 'PCS';
                $unit_price = $poItem ? floatval($poItem->material_value ?? 0) : $poUnitPrice;
                $igstRate = $invoiceGstRate;

                // Compute amounts
                $amount = $pi->total_quantity * $unit_price;
                $discountPct = $vendor->discount ?? 0;
                $discountAmount = ($amount * $discountPct) / 100;
                $taxableValue = $amount - $discountAmount;
                $igstAmount = ($taxableValue * $igstRate) / 100;

                $items[] = [
                    'description' => $description,
                    'hsn_code' => $hsn_code,
                    'order_no' => $po_details->po_num ?? '',
                    'style' => $style,
                    'location' => $location,
                    'colors' => $pi->colors,
                    'total_cartons' => $pi->carton_counts,
                    'unit' => $uom,
                    'size' => $pi->size,
                    'qty' => $pi->total_quantity,
                    'rate' => $unit_price,
                    'amount' => $amount,
                    'discount' => $discountAmount,
                    'taxable_value' => $taxableValue,
                    'igst_rate' => $igstRate,
                    'igst_amount' => $igstAmount,
                ];
            }
        } else {
            // Original logic for other vendors - Group items by size only
            $packedItems = PackingListItem::whereIn('packing_list_id', $packIds)
                ->select([
                    'size',
                    DB::raw('GROUP_CONCAT(DISTINCT color ORDER BY color SEPARATOR ", ") AS colors'),
                    DB::raw('SUM(quantity) AS total_quantity'),
                    DB::raw('COUNT(DISTINCT carton_name) AS carton_counts'),
                ])
                ->groupBy('size')
                ->get();

            $packedItems = $this->sortPackedItemsBySize($packedItems, (int) $po_details->id);

            foreach ($packedItems as $pi) {
                $description = $style = $hsn_code = '';
                $uom = 'PCS';
                $unit_price = $poUnitPrice;

                // Choose a representative color for lookups
                $colors = explode(',', $pi->colors);
                $firstColor = trim($colors[0]);

                // Fetch PoItems by representative color & size
                $itm = PoItems::where('po_id', $po_details->id)
                    ->where('size', $pi->size)
                    ->where('color', $firstColor)
                    ->first();

                // Use invoice GST rate
                $igstRate = $invoiceGstRate;

                switch ($vendor->id) {
                    case 1:
                    case 5:
                    case 6:
                        $description = $articleInfo['Article description'] ?? '';
                        $style = $articleInfo['ARTICLE'] ?? '';
                        if ($itm) {
                            $hsn_code = $itm->hsn_code;
                            $uom = $itm->uom;
                        }
                        break;

                    case 4:
                        $poSize = PoSizes::where('po_id', $po_details->id)
                            ->where('size', $pi->size)
                            ->where('color', $firstColor)
                            ->first();
                        if ($poSize) {
                            $unit_price = $poSize->unit_price ?: $unit_price;
                            $hsn_code = $poSize->hsn_code ?? '';
                            $uom = $poSize->uom ?? 'PCS';
                        }
                        if ($itm) {
                            $unit_price = $unit_price ?: floatval($itm->unit_price);
                            $hsn_code = $hsn_code ?: $itm->hsn_code;
                            $uom = $uom ?: $itm->uom;
                            $description = $itm->part_description ?? '';
                            $style = $itm->article_number ?? '';
                        }
                        break;

                    case 2:
                    case 3:
                        if ($itm) {
                            $unit_price = floatval($itm->unit_price ?? 0);
                            $hsn_code = $itm->hsn_code ?? '';
                            $uom = $itm->uom ?? 'PCS';
                            if ($vendor->id === 2) {
                                $description = $itm->type;
                                $style = $itm->article_number;
                            } else {
                                $description = $itm->style_description;
                                $style = $itm->article_number;
                            }
                        }
                        break;

                    case 8:
                        $dmartMeta = $this->getDmartItemMeta($po_details, $articleInfo);
                        $description = $dmartMeta['description'];
                        $style = $dmartMeta['style'];
                        $hsn_code = $dmartMeta['hsn_code'];
                        $uom = $dmartMeta['uom'];
                        $unit_price = $dmartMeta['unit_price'];
                        break;

                    case 9:
                        $rrMeta = $this->getRareRabbitItemMeta($po_details, $articleInfo, $itm);
                        $description = $rrMeta['description'];
                        $style = $rrMeta['style'];
                        $hsn_code = $rrMeta['hsn_code'];
                        $uom = $rrMeta['uom'];
                        $unit_price = $rrMeta['unit_price'];
                        break;

                    default:
                        $description = $articleInfo['Article description'] ?? '';
                        $style = $articleInfo['ARTICLE'] ?? '';
                        break;
                }

                // Fallback hsn_code
                if (empty($hsn_code) && $itm) {
                    $hsn_code = $itm->hsn_code;
                    $uom = $itm->uom;
                }

                // Compute amounts
                $amount = $pi->total_quantity * $unit_price;
                $discountPct = $vendor->discount ?? 0;
                $discountAmount = ($amount * $discountPct) / 100;
                $taxableValue = $amount - $discountAmount;
                $igstAmount = ($taxableValue * $igstRate) / 100;

                $items[] = [
                    'description' => $description,
                    'hsn_code' => $hsn_code,
                    'style' => $style,
                    'colors' => $pi->colors,
                    'total_cartons' => $pi->carton_counts,
                    'unit' => $uom,
                    'size' => $pi->size,
                    'qty' => $pi->total_quantity,
                    'rate' => $unit_price,
                    'amount' => $amount,
                    'discount' => $discountAmount,
                    'taxable_value' => $taxableValue,
                    'igst_rate' => $igstRate,
                    'igst_amount' => $igstAmount,
                ];
            }
        }

        $billTo = json_decode($invoice->bill_to_details, true) ?: [];
        $shipTo = json_decode($invoice->ship_to_details, true) ?: [];
        $transpDet = json_decode($invoice->transporter_details, true) ?: [];
        $irnDetails = json_decode($invoice->irn_details, true) ?: [];

        // Format transporter date
        if (!empty($transpDet['transport_date_time'])) {
            $transpDet['transport_date_time'] = $this->convertDateForInput($transpDet['transport_date_time']);
        }

        if (!empty($billTo['billed_state'])) {
            $bs = StateMaster::find($billTo['billed_state']);
            $billTo['billed_state_name'] = $bs->name ?? null;
            $billTo['billed_state_code'] = $bs->code ?? null;
        }
        if (!empty($shipTo['shipped_state'])) {
            $ss = StateMaster::find($shipTo['shipped_state']);
            $shipTo['shipped_state_name'] = $ss->name ?? null;
            $shipTo['shipped_state_code'] = $ss->code ?? null;
        }
        if (!empty($transpDet['transport_name'])) {
            $tp = TransportMaster::find($transpDet['transport_name']);
            $transpDet['transport_name_display'] = $tp->name ?? null;
        }

        $invoiceData = [
            'ref_no' => $invoice->ref_no,
            'inv_date' => $invoice->inv_date,
            'da_no' => $invoice->da_no,
            'po_num' => $po_details->po_num,
            'customer_po_no' => ($vendor->id === 3 && isset($articleInfo['customer_po_no']))
                ? $articleInfo['customer_po_no']
                : '',
        ];

        // return view('invoice.update_pdf', [
        //     'invoice' => $invoiceData,
        //     'po_details' => $po_details,
        //     'vendor' => $vendor,
        //     'state' => $state,
        //     'invoice_item_details' => $items,
        //     'packCartonCounts' => $packCartonCounts,
        //     'totalCartonsInInvoice' => $totalCartonsInInvoice,
        //     'bill_to_details' => $billTo,
        //     'ship_to_details' => $shipTo,
        //     'transporter_details' => $transpDet,
        //     'irn_details' => $irnDetails,
        //     'business_settings' => $businessSettings,
        // ]);

        return Pdf::loadView('invoice.update_pdf', [
            'invoice'              => $invoiceData,
            'po_details'           => $po_details,
            'vendor'               => $vendor,
            'state'                => $state,
            'invoice_item_details' => $items,
            'packCartonCounts' => $packCartonCounts,
            'totalCartonsInInvoice' => $totalCartonsInInvoice,
            'bill_to_details'      => $billTo,
            'ship_to_details'      => $shipTo,
            'transporter_details'  => $transpDet,
            'irn_details'          => $irnDetails,
            'business_settings'    => $businessSettings,
        ])
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isRemoteEnabled', true)
            ->setPaper('a4', 'portrait')
            ->stream('invoice.pdf');
    }

    public function master()
    {
        $page_data = [
            'page_title' => "Invoice Master",
            'page_main_title' => "Invoice Master",
            'page_child_title' => "Invoice Master",
            'isSuperAdmin' => $this->isSuperAdmin,
            'statuses' => InvoiceStatusMaster::where('status', 0)->get(),
            'vendors' => VendorMaster::where('status', 0)->get(),
        ];
        return view('invoice.master', $page_data);
    }

    public function table(Request $request)
    {
        $query = InvoiceMaster::with(['po.vendor', 'invoiceStatus'])
            ->where('status', 0)
            ->orderBy('id', 'desc');

        // Apply filters only if they are provided
        if ($request->filled('vendor_id') && $request->vendor_id != '') {
            $query->whereHas('po', function ($q) use ($request) {
                $q->where('vendor_id', $request->vendor_id);
            });
        }

        if ($request->filled('status_id') && $request->status_id != '') {
            $query->where('invoice_status_id', $request->status_id);
        }

        if (
            $request->filled('from_date') && $request->filled('to_date') &&
            $request->from_date != '' && $request->to_date != ''
        ) {
            $query->whereBetween('inv_date', [$request->from_date, $request->to_date]);
        }

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('checkbox_sno', function ($invoice) use ($request) {
                // Get current page and page length from request
                $page = $request->get('start', 0);
                $length = $request->get('length', 10);

                // Calculate row number
                static $counter = null;
                if ($counter === null) {
                    $counter = $page;
                }
                $counter++;

                return '<input type="checkbox" class="form-check-input invoice-checkbox" value="' . $invoice->id . '"> ' . $counter;
            })
            ->addColumn('ref_no_actions', function ($invoice) {
                $transportStatus = $this->checkTransportCompletion($invoice);
                $tooltipText = $transportStatus === 'transport-complete' ? 'Transport Details Complete' : 'Transport Details Incomplete';

                // Check if vendor ID is 7 to show Update DA Number option
                $vendorId = $invoice->po->vendor->id ?? 0;
                $updateDaOption = '';
                if ($vendorId == 7) {
                    $updateDaOption = '<li><a class="dropdown-item update_da_number" data-id="' . $invoice->id . '" data-current-da="' . ($invoice->da_no ?? '') . '" href="javascript:void(0);">Update DA Number</a></li>';
                }

                return '<div class="text-center">
            <div class="dropdown">
                <button class="btn btn-primary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    ' . $invoice->ref_no . '
                </button>
                <ul class="dropdown-menu">
                    <li><a class="dropdown-item view_invoice" data-id="' . $invoice->id . '" href="javascript:void(0);">View</a></li>
                    <li><a class="dropdown-item view_history" data-id="' . $invoice->id . '" data-ref-no="' . $invoice->ref_no . '" href="javascript:void(0);">View History</a></li>
                    <li><a class="dropdown-item update_invoice" data-id="' . $invoice->id . '" href="javascript:void(0);">Update Invoice Details</a></li>
                    <li><a class="dropdown-item update_grn" data-id="' . $invoice->id . '" href="javascript:void(0);">Update GRN Details</a></li>
                    ' . $updateDaOption . '
                    <li><a class="dropdown-item" target="_blank" href="' . route('generateInvoice', ['id' => $invoice->id]) . '">Print</a></li>
                    <li><a class="dropdown-item delete_invoice" data-id="' . $invoice->id . '" href="javascript:void(0);">Delete</a></li>
                </ul>
            </div>
            <div class="progress-container">
                <div class="progress-circle ' . $transportStatus . '" title="' . $tooltipText . '"></div>
            </div>
        </div>';
            })
            ->addColumn('vendor_name', function ($invoice) {
                return $invoice->po->vendor->name ?? 'N/A';
            })
            ->addColumn('po_number', function ($invoice) {
                return $invoice->po->po_num ?? 'N/A';
            })
            ->addColumn('formatted_date', function ($invoice) {
                return \Carbon\Carbon::parse($invoice->created_at)->format('d-m-Y h:i A');
            })
            ->addColumn('status_badge', function ($invoice) {
                $statusName = $invoice->invoiceStatus->name ?? 'N/A';
                $badgeClass = $this->getStatusBadgeClass($statusName);

                return '<span class="badge ' . $badgeClass . ' status-badge">' . $statusName . '</span>';
            })
            ->rawColumns(['checkbox_sno', 'ref_no_actions', 'status_badge'])
            ->make(true);
    }

    private function checkTransportCompletion($invoice)
    {
        $transporterDetails = json_decode($invoice->transporter_details, true);

        if (empty($transporterDetails)) {
            return 'transport-incomplete';
        }

        // Check if all required transport fields are filled
        $requiredTransportFields = [
            'transport_name',
            'mode_of_transport',
            'transport_vehicle_no',
            'transport_distance',
            'transport_date_time'
        ];

        $allFieldsFilled = true;
        foreach ($requiredTransportFields as $field) {
            if (empty($transporterDetails[$field]) || $transporterDetails[$field] === null || $transporterDetails[$field] === '') {
                $allFieldsFilled = false;
                break;
            }
        }

        return $allFieldsFilled ? 'transport-complete' : 'transport-incomplete';
    }

    private function getStatusBadgeClass($status)
    {
        switch (strtolower(trim($status))) {
            case 'invoiced':
                return 'bg-info text-white';
            case 'in transit':
                return 'bg-warning text-dark';
            case 'grn pending':
                return 'bg-warning text-dark';
            case 'grn done':
                return 'bg-primary text-white';
            case 'payment pending':
                return 'bg-orange text-white';
            case 'payment received':
                return 'bg-success text-white';
            case 'invoice not disposed':
                return 'bg-secondary text-white';
            case 'cancelled':
                return 'bg-danger text-white';
            default:
                return 'bg-light text-dark';
        }
    }

    public function bulkStatusUpdate(Request $request)
    {
        try {
            $request->validate([
                'ids' => 'required|array',
                'ids.*' => 'exists:invoice_masters,id',
                'status_id' => 'required|exists:invoice_status_master,id',
                'selected_date' => 'nullable|date'
            ]);

            $ids = $request->ids;
            $statusId = $request->status_id;
            $selectedDate = $request->selected_date;

            // Update invoice status
            InvoiceMaster::whereIn('id', $ids)->update(['invoice_status_id' => $statusId]);

            // Log history for all invoices
            foreach ($ids as $invoiceId) {
                InvoiceHistoryMaster::create([
                    'invoice_id'        => $invoiceId,
                    'invoice_status_id' => $statusId,
                    'created_at'        => now(),
                    'created_by'        => auth()->id(),
                ]);
            }

            // If status = 3, also update reached_date
            if ($statusId == 3 && $selectedDate) {
                foreach ($ids as $invoiceId) {
                    $invoice = InvoiceMaster::where('status', '!=', 2)->find($invoiceId);

                    if ($invoice) {
                        // Decode existing GRN details or start fresh
                        $existingGrnDetails = json_decode($invoice->grn_details, true) ?? [];

                        // Define defaults for all GRN fields
                        $grnDetails = array_merge([
                            'asn_no' => null,
                            'asn_date' => null,
                            'lr_no' => null,
                            'transport_name' => null,
                            'transporter_per_cost' => null,
                            'dispatched_date' => null,
                            'reached_date' => null,
                            'pod_date' => null,
                            'grn_date' => null,
                            'grn_qty' => null,
                            'short_inv_vs_grn' => null,
                            'discrepancy' => null,
                            'remarks' => null,
                            'transport_cost_total' => null,
                            'debit_note_value' => null,
                            'debit_note_tax_rate' => null,
                            'debit_note_tax_amount' => null,
                            'total_debit_note_value' => null,
                            'business_head' => null,
                            'grn_status' => null,
                            'status' => null,
                            'week' => null,
                            'fl_clear_date' => null,
                        ], $existingGrnDetails);

                        // Update reached_date only
                        $grnDetails['reached_date'] = $selectedDate;

                        // Save back
                        $invoice->update([
                            'grn_details' => json_encode($grnDetails)
                        ]);
                    }
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Successfully updated ' . count($ids) . ' invoice(s)'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating invoices: ' . $e->getMessage()
            ], 500);
        }
    }

    public function invoice_details_edit(Request $request)
    {
        $invoice = InvoiceMaster::find($request->id);
        $vendor = VendorMaster::find($invoice->vendor_id);
        $states = StateMaster::all();
        $transports = TransportMaster::where('status', 0)->get();

        // Get invoice country - defaults to 'India' if not set
        $invoiceCountry = $invoice->country ?? 'India';

        // Decode JSON data or use empty arrays as fallback
        $billedToDetails = json_decode($invoice->bill_to_details, true) ?? [];
        $shippedToDetails = json_decode($invoice->ship_to_details, true) ?? [];
        $irnDetails = json_decode($invoice->irn_details, true) ?? [];
        $transportDetails = json_decode($invoice->transporter_details, true) ?? [];

        // Populate billed to details (always use India/default billing info)
        if (empty($billedToDetails)) {
            $billedToDetails = [
                'billed_legal_name' => $vendor->billing_legal_name ?? '',
                'billed_address_1' => $vendor->billing_address_1 ?? '',
                'billed_address_2' => $vendor->billing_address_2 ?? '',
                'billed_city' => $vendor->billing_city_town_village ?? '',
                'billed_state' => $vendor->billing_state_id ?? '',
                'billed_gst_no' => $vendor->billing_gst_no ?? '',
                'billed_pan_no' => $vendor->billing_pan_no ?? '',
                'billed_pincode' => $vendor->billing_pincode ?? '',
                'billed_gst_type' => $vendor->billing_gst_type ?? '',
            ];
        }

        // Populate shipped to details based on country
        if (empty($shippedToDetails)) {
            if (strtolower($invoiceCountry) === 'india') {
                // Use India shipping details
                $shippedToDetails = [
                    'shipped_legal_name' => $vendor->shipping_legal_name ?? '',
                    'shipped_address_1' => $vendor->shipping_address_1 ?? '',
                    'shipped_address_2' => $vendor->shipping_address_2 ?? '',
                    'shipped_city' => $vendor->shipping_city_town_village ?? '',
                    'shipped_state' => $vendor->shipping_state_id ?? '',
                    'shipped_gst_no' => $vendor->shipping_gst_no ?? '',
                    'shipped_pan_no' => $vendor->shipping_pan_no ?? '',
                    'shipped_pincode' => $vendor->shipping_pincode ?? '',
                    'shipped_place_of_supply' => $vendor->shipping_place_supply ?? '',
                ];
            } else {
                // Use UAE shipping details for other countries
                $shippedToDetails = [
                    'shipped_legal_name' => $vendor->uae_shipping_legal_name ?? '',
                    'shipped_address_1' => $vendor->uae_shipping_address_1 ?? '',
                    'shipped_address_2' => $vendor->uae_shipping_address_2 ?? '',
                    'shipped_city' => $vendor->uae_shipping_city_town_village ?? '',
                    'shipped_state' => '',
                    'shipped_gst_no' => '',
                    'shipped_pan_no' => '',
                    'shipped_pincode' => '',
                    'shipped_place_of_supply' => $vendor->uae_shipping_place_supply ?? '',
                ];
            }
        }

        // Handle transport distance - show stored or fallback to vendor
        if (isset($transportDetails['transport_distance']) && $transportDetails['transport_distance'] != "") {
            $transportDetails['transport_distance'] = $transportDetails['transport_distance'];
        } else {
            $transportDetails['transport_distance'] = $vendor->shipping_distance ?? '';
        }

        // Handle transport doc no - show stored value or extract from invoice number
        if (!empty($transportDetails['transport_doc_no'])) {
            // Always keep and show existing stored value, whatever it is
            $transportDetails['transport_doc_no'] = $transportDetails['transport_doc_no'];
        } else {
            // Only extract from invoice ref_no if no stored value exists
            $transportDetails['transport_doc_no'] = $this->extractTransportDocNumber($invoice['ref_no']);
        }

        // Handle transport date - convert format if needed
        if (isset($transportDetails['transport_date_time']) && $transportDetails['transport_date_time'] != "") {
            $transportDetails['transport_date_time'] = $this->convertDateForInput($transportDetails['transport_date_time']);
        }

        $invoice->inv_date = $this->formatDateForInput($invoice->inv_date);

        return view('invoice.invoice_details', compact(
            'invoice',
            'vendor',
            'states',
            'transports',
            'billedToDetails',
            'shippedToDetails',
            'irnDetails',
            'transportDetails',
            'invoiceCountry'
        ));
    }

    private function formatDateForInput($date)
    {
        if (empty($date)) {
            return '';
        }

        try {
            // Try direct Carbon parsing first
            return \Carbon\Carbon::parse($date)->format('Y-m-d');
        } catch (\Exception $e) {
            // If parse() fails, try manually with known formats
            $formats = [
                'd-m-Y',
                'd/m/Y',
                'd.m.Y',
                'd-m-y',
                'Y-m-d',
                'Y/m/d',
                'Y.m.d',
                'm-d-Y',
                'm/d/Y',
                'd M Y',
                'M d, Y'
            ];

            foreach ($formats as $format) {
                try {
                    return \Carbon\Carbon::createFromFormat($format, $date)->format('Y-m-d');
                } catch (\Exception $e2) {
                    continue;
                }
            }
        }

        // If nothing works, return blank instead of breaking UI
        return '';
    }

    /**
     * Extract transport document number from invoice reference number
     * Format: CCPL250329/25-26 -> 250329
     */
    private function extractTransportDocNumber($refNo)
    {
        if (empty($refNo)) {
            return '';
        }

        // Check if format matches CCPL[numbers]/[numbers]-[numbers]
        if (preg_match('/^CCPL(\d+)\/\d{2}-\d{2}$/', $refNo, $matches)) {
            return $matches[1]; // Return the number after CCPL
        }

        return ''; // Return empty if format doesn't match
    }

    /**
     * Convert date format for input field (Y-m-d)
     */
    private function convertDateForInput($dateString)
    {
        if (empty($dateString)) {
            return '';
        }

        // If already in Y-m-d format, return as is
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateString)) {
            return $dateString;
        }

        // Try to parse different formats
        $formats = [
            'd-M-y',     // 15-Sep-25
            'd-m-Y',     // 15-09-2025
            'd/m/Y',     // 15/09/2025
            'd.m.Y'      // 15.09.2025
        ];

        foreach ($formats as $format) {
            try {
                $date = \DateTime::createFromFormat($format, $dateString);
                if ($date && $date->format($format) === $dateString) {
                    return $date->format('Y-m-d');
                }
            } catch (\Exception $e) {
                continue;
            }
        }

        return ''; // Return empty if no format matches
    }

    public function invoice_details_update(Request $request)
    {
        try {
            $invoice = InvoiceMaster::findOrFail($request->id);

            // Prepare bill_to_details JSON
            $billToDetails = json_encode([
                'billed_legal_name' => $request->billed_legal_name,
                'billed_address_1' => $request->billed_address_1,
                'billed_address_2' => $request->billed_address_2,
                'billed_city' => $request->billed_city,
                'billed_state' => $request->billed_state,
                'billed_gst_no' => $request->billed_gst_no,
                'billed_pan_no' => $request->billed_pan_no,
                'billed_pincode' => $request->billed_pincode,
                'billed_gst_type' => $request->billed_gst_type,
            ]);

            // Prepare ship_to_details JSON
            $shipToDetails = json_encode([
                'shipped_legal_name' => $request->shipped_legal_name,
                'shipped_address_1' => $request->shipped_address_1,
                'shipped_address_2' => $request->shipped_address_2,
                'shipped_city' => $request->shipped_city,
                'shipped_state' => $request->shipped_state,
                'shipped_gst_no' => $request->shipped_gst_no,
                'shipped_pan_no' => $request->shipped_pan_no,
                'shipped_pincode' => $request->shipped_pincode,
                'shipped_place_of_supply' => $request->shipped_place_of_supply,
            ]);

            // Prepare transporter_details JSON
            $transporterDetails = json_encode([
                'transport_name' => $request->transport_name,
                'mode_of_transport' => $request->mode_of_transport,
                'transport_doc_no' => $request->transport_doc_no,
                'transport_date_time' => $request->transport_date_time,
                'transport_vehicle_no' => $request->transport_vehicle_no,
                'transport_distance' => $request->transport_distance,
            ]);

            // Update invoice
            if (!empty($request->invoice_no)) {
                $this->releaseDeletedInvoiceRefNo($request->invoice_no);
            }

            $invoice->update([
                'ref_no' => $request->invoice_no,
                'inv_date' => $request->invoice_date,
                'bill_to_details' => $billToDetails,
                'ship_to_details' => $shipToDetails,
                'transporter_details' => $transporterDetails,
                'updated_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Invoice updated successfully!'
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->errorInfo[1] == 1062) { // Duplicate entry error
                return response()->json([
                    'success' => false,
                    'message' => 'Invoice number already exists. Please use a different invoice number.',
                    'duplicate' => true
                ], 422);
            }

            return response()->json([
                'success' => false,
                'message' => 'Failed to update invoice: ' . $e->getMessage()
            ], 500);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update invoice: ' . $e->getMessage()
            ], 500);
        }
    }

    public  function extractSlashNumbers(string $code): string
    {
        // Split into up to 3 parts and pad missing with a space
        $parts = explode('/', $code, 3);
        $parts = array_pad($parts, 3, ' ');

        // Get only digits for the middle part (e.g., 250277)
        $firstNum  = (preg_match('/\d+/', $parts[1], $m1)) ? $m1[0] : ' ';

        // Get digits or digit-range (e.g., 25-26) for the last part
        //$secondNum = (preg_match('/\d+(?:-\d+)?/', $parts[2], $m2)) ? $m2[0] : ' ';

        return $firstNum;
    }

    public function grn_details_edit(Request $request)
    {
        $invoice = InvoiceMaster::with(['po.vendor'])->find($request->id);
        $GrnDetails = json_decode($invoice->grn_details, true) ?? [];

        // Get transport details from transporter_details
        $transporterDetails = json_decode($invoice->transporter_details, true) ?? [];

        // Get transport name from transport_master if transport_name exists
        $transportName = '';
        if (!empty($transporterDetails['transport_name'])) {
            $transport = \App\Models\TransportMaster::find($transporterDetails['transport_name']);
            $transportName = $transport ? $transport->name : '';
        }

        $dispatchedDate = '';
        if (!empty($transporterDetails['transport_date_time'])) {
            try {
                $date = \DateTime::createFromFormat('d-M-y', $transporterDetails['transport_date_time']);
                if ($date) {
                    $dispatchedDate = $date->format('Y-m-d');
                }
            } catch (\Exception $e) {
            }
        }

        // Get invoice data for calculations
        $invoiceData = $this->getInvoiceCalculationData($invoice);

        return view('invoice.grn_details', compact(
            'invoice',
            'GrnDetails',
            'invoiceData',
            'transportName',
            'dispatchedDate'
        ));
    }

    private function getInvoiceCalculationData($invoice)
    {
        $po_details = $invoice->po;
        $vendor = $po_details->vendor;

        // Get all packing list IDs for this invoice
        $packIds = explode(',', $invoice->pack_ids);

        // Get total quantity from packing lists
        $totalInvoiceQty = PackingListItem::whereIn('packing_list_id', $packIds)
            ->sum('quantity');

        // Get GST rate from invoice
        $gstRate = floatval($invoice->gst);

        // Get vendor discount
        $discountPct = $vendor->discount ?? 0;

        // Calculate unit price based on vendor-specific logic (same as generateInvoice)
        $poUnitPrice = floatval($po_details->vcp);
        $articleInfo = json_decode($po_details->article_info, true) ?: [];

        // Group items by size to get representative items for unit price calculation
        $packedItems = PackingListItem::whereIn('packing_list_id', $packIds)
            ->select([
                'size',
                'color',
                DB::raw('SUM(quantity) AS total_quantity'),
            ])
            ->groupBy(['size', 'color'])
            ->get();

        $weightedUnitPrice = 0;
        $totalCalculatedQty = 0;

        foreach ($packedItems as $pi) {
            $unit_price = $poUnitPrice; // Default unit price

            // Get PoItems for this specific color and size
            $itm = PoItems::where('po_id', $po_details->id)
                ->where('size', $pi->size)
                ->where('color', $pi->color)
                ->first();

            // Apply vendor-specific logic for unit price
            switch ($vendor->id) {
                case 1:
                case 5:
                case 6:
                    // Use PO VCP price (already set as default)
                    break;

                case 4:
                    $poSize = PoSizes::where('po_id', $po_details->id)
                        ->where('size', $pi->size)
                        ->where('color', $pi->color)
                        ->first();
                    if ($poSize) {
                        $unit_price = $poSize->unit_price ?: $unit_price;
                    }
                    if ($itm) {
                        $unit_price = $unit_price ?: floatval($itm->unit_price);
                    }
                    break;

                case 2:
                case 3:
                    if ($itm) {
                        $unit_price = floatval($itm->unit_price ?? 0);
                    }
                    break;

                case 8:
                    $dmartMeta = $this->getDmartItemMeta($po_details, $articleInfo);
                    $unit_price = $dmartMeta['unit_price'];
                    break;

                case 9:
                    $rrMeta = $this->getRareRabbitItemMeta($po_details, $articleInfo, $itm);
                    $unit_price = $rrMeta['unit_price'];
                    break;

                default:
                    // Use PO VCP price (already set as default)
                    break;
            }

            // Calculate weighted unit price
            $itemQty = $pi->total_quantity;
            $weightedUnitPrice += ($unit_price * $itemQty);
            $totalCalculatedQty += $itemQty;
        }

        // Calculate average unit price across all items
        $averageUnitPrice = $totalCalculatedQty > 0 ? ($weightedUnitPrice / $totalCalculatedQty) : $poUnitPrice;

        // Apply discount to get final unit price
        $discountAmount = ($averageUnitPrice * $discountPct) / 100;
        $unitPriceAfterDiscount = $averageUnitPrice - $discountAmount;

        return [
            'total_invoice_qty' => $totalInvoiceQty,
            'unit_price_after_discount' => $unitPriceAfterDiscount,
            'unit_price_before_discount' => $averageUnitPrice,
            'discount_percentage' => $discountPct,
            'discount_amount_per_unit' => $discountAmount,
            'gst_rate' => $gstRate,
            'vendor_id' => $vendor->id,
            'vendor_name' => $vendor->name
        ];
    }

    public function grn_details_update(Request $request)
    {
        try {
            $invoice = InvoiceMaster::find($request->id);

            // Prepare GRN details JSON with all fields
            $GrnDetails = [
                'asn_no' => $request->asn_no,
                'asn_date' => $request->asn_date,
                'lr_no' => $request->lr_no,
                'transport_name' => $request->transport_name,
                'transporter_per_cost' => $request->transporter_per_cost,
                'dispatched_date' => $request->dispatched_date,
                'reached_date' => $request->reached_date,
                'pod_date' => $request->pod_date,
                'grn_date' => $request->grn_date,
                'grn_qty' => $request->grn_qty,
                'short_inv_vs_grn' => $request->short_inv_vs_grn,
                'discrepancy' => $request->discrepancy,
                'remarks' => $request->remarks,
                'transport_cost_total' => $request->transport_cost_total,
                'debit_note_value' => $request->debit_note_value,
                'debit_note_tax_rate' => $request->debit_note_tax_rate,
                'debit_note_tax_amount' => $request->debit_note_tax_amount,
                'total_debit_note_value' => $request->total_debit_note_value,
                'business_head' => $request->business_head,
                'grn_status' => $request->grn_status,
                'status' => $request->status,
                'week' => $request->week,
                'fl_clear_date' => $request->fl_clear_date,
            ];

            $invoice->update([
                'grn_details' => json_encode($GrnDetails),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'GRN Details updated successfully!',
                'invoice_id' => $request->id
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ]);
        }
    }

    public function grn_entry()
    {
        // Get invoices with their related data
        $invoices = InvoiceMaster::with(['po.vendor'])
            ->where('status', 0)
            ->where('invoice_status_id', 3)
            ->orderBy('id', 'desc')
            ->get();

        // Calculate invoice quantities for each invoice
        foreach ($invoices as $invoice) {
            $invoice->invoiceData = $this->getInvoiceCalculationData($invoice);
        }

        $page_data = [
            'page_title' => "GRN Entry",
            'page_main_title' => "Invoice",
            'page_child_title' => "GRN Entry",
            'isSuperAdmin' => $this->isSuperAdmin,
            'InvoiceMaster' => $invoices,
        ];

        return view('invoice.grn_entry', $page_data);
    }

    public function grn_entry_details_update(Request $request)
    {
        try {
            // Validate required fields
            $request->validate([
                'id' => 'required|exists:invoice_masters,id',
                'grn_date' => 'required|date',
                'grn_qty' => 'required|numeric|min:0'
            ]);

            $invoice = InvoiceMaster::find($request->id);

            if (!$invoice) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invoice not found'
                ]);
            }

            // Get existing GRN details
            $existingGrnDetails = json_decode($invoice->grn_details, true) ?? [];

            // Prepare updated GRN details JSON with all fields
            $GrnDetails = array_merge($existingGrnDetails, [
                'asn_no' => $request->asn_no ?? $existingGrnDetails['asn_no'] ?? null,
                'asn_date' => $request->asn_date ?? $existingGrnDetails['asn_date'] ?? null,
                'lr_no' => $request->lr_no ?? $existingGrnDetails['lr_no'] ?? null,
                'transport_name' => $request->transport_name ?? $existingGrnDetails['transport_name'] ?? null,
                'transporter_per_cost' => $request->transporter_per_cost ?? $existingGrnDetails['transporter_per_cost'] ?? null,
                'dispatched_date' => $request->dispatched_date ?? $existingGrnDetails['dispatched_date'] ?? null,
                'reached_date' => $request->reached_date ?? $request->grn_date ?? $existingGrnDetails['reached_date'] ?? null,
                'pod_date' => $request->pod_date ?? $request->grn_date ?? $existingGrnDetails['pod_date'] ?? null,
                'grn_date' => $request->grn_date,
                'grn_qty' => $request->grn_qty,
                'short_inv_vs_grn' => $request->short_inv_vs_grn ?? '0.00',
                'discrepancy' => $request->discrepancy ?? 'nil',
                'remarks' => $request->remarks ?? $existingGrnDetails['remarks'] ?? null,
                'transport_cost_total' => $request->transport_cost_total ?? $existingGrnDetails['transport_cost_total'] ?? null,
                'debit_note_value' => $request->debit_note_value ?? $existingGrnDetails['debit_note_value'] ?? null,
                'debit_note_tax_rate' => $request->debit_note_tax_rate ?? $existingGrnDetails['debit_note_tax_rate'] ?? null,
                'debit_note_tax_amount' => $request->debit_note_tax_amount ?? $existingGrnDetails['debit_note_tax_amount'] ?? null,
                'total_debit_note_value' => $request->total_debit_note_value ?? $existingGrnDetails['total_debit_note_value'] ?? null,
                'business_head' => $request->business_head ?? $existingGrnDetails['business_head'] ?? null,
                'grn_status' => $request->grn_status ?? null,
                'status' => $request->status ?? null,
                'week' => $request->week ?? 'Week ' . date('W') ?? $existingGrnDetails['week'] ?? null,
                'fl_clear_date' => $request->fl_clear_date ?? $existingGrnDetails['fl_clear_date'] ?? null,
            ]);

            $invoice->update([
                'grn_details' => json_encode($GrnDetails),
                'invoice_status_id' => 4,
            ]);

            InvoiceHistoryMaster::create([
                'invoice_id'        => $invoice->id,
                'invoice_status_id' => 4,
                'created_at'        => now(),
                'created_by'        => auth()->id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'GRN Details updated successfully!',
                'invoice_id' => $request->id,
                'discrepancy' => $request->discrepancy
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation Error: ' . implode(', ', $e->errors())
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }

    public function updateDaNumber(Request $request)
    {
        try {
            $request->validate([
                'invoice_id' => 'required|exists:invoice_masters,id',
                'da_number' => 'required|string|max:255'
            ]);

            $invoice = InvoiceMaster::find($request->invoice_id);

            // Verify that this invoice belongs to vendor ID 7
            if ($invoice->po->vendor_id != 7) {
                return response()->json([
                    'success' => false,
                    'message' => 'DA Number can only be updated for the specified vendor.'
                ]);
            }

            $invoice->da_no = $request->da_number;
            $invoice->save();

            return response()->json([
                'success' => true,
                'message' => 'DA Number updated successfully!'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating DA Number: ' . $e->getMessage()
            ]);
        }
    }

    public function invoice_details(Request $request)
    {
        $invoice = InvoiceMaster::with([
            'po.vendor.state',
            'invoiceStatus'
        ])->findOrFail($request->id);

        $invoiceSummary = $this->getInvoiceSummaryData($invoice);

        return view('invoice.details', compact('invoice', 'invoiceSummary'));
    }

    public function invoice_history_details(Request $request)
    {
        $invoice = InvoiceMaster::with([
            'po.vendor.state',
            'invoiceStatus'
        ])->findOrFail($request->id);

        // Get history
        $history = InvoiceHistoryMaster::with(['invoiceStatus'])
            ->where('invoice_id', $request->id)
            ->where('status', 0)
            ->orderBy('created_at', 'desc')
            ->get();

        return view('invoice.history', compact('invoice', 'history'));
    }

    private function getInvoiceSummaryData($invoice)
    {
        $po_details = $invoice->po;
        $vendor = $po_details->vendor;

        // Get business settings
        $businessSettings = BusinessSettingMaster::whereIn('name', [
            'nsme_register_no',
            'nsme_register_date',
            'nsme_type',
            'nsme_sector',
            'business_pan_no',
            'business_gst_no'
        ])->pluck('value', 'name')->toArray();

        // Get packing details
        $packIds = explode(',', $invoice->pack_ids);
        $totalCartonsInInvoice = PackingListItem::whereIn('packing_list_id', $packIds)
            ->distinct('carton_name')
            ->count();

        // Get invoice GST rate
        $invoiceGstRate = floatval($invoice->gst);

        // Group items by size (for simple summary)
        $packedItems = PackingListItem::whereIn('packing_list_id', $packIds)
            ->select([
                'size',
                DB::raw('GROUP_CONCAT(DISTINCT color ORDER BY color SEPARATOR ", ") AS colors'),
                DB::raw('SUM(quantity) AS total_quantity'),
                DB::raw('COUNT(DISTINCT carton_name) AS carton_counts'),
            ])
            ->groupBy('size')
            ->get();

        // Get detailed items (like in PDF)
        $detailedItems = [];
        $poUnitPrice = floatval($po_details->vcp);
        $articleInfo = json_decode($po_details->article_info, true) ?: [];

        foreach ($packedItems as $pi) {
            $description = $style = $hsn_code = '';
            $uom = 'PCS';
            $unit_price = $poUnitPrice;

            // Choose a representative color for lookups
            $colors = explode(',', $pi->colors);
            $firstColor = trim($colors[0]);

            // Fetch PoItems by representative color & size
            $itm = PoItems::where('po_id', $po_details->id)
                ->where('size', $pi->size)
                ->where('color', $firstColor)
                ->first();

            switch ($vendor->id) {
                case 1:
                case 5:
                case 6:
                    $description = $articleInfo['Article description'] ?? '';
                    $style = $articleInfo['ARTICLE'] ?? '';
                    if ($itm) {
                        $hsn_code = $itm->hsn_code;
                        $uom = $itm->uom;
                    }
                    break;

                case 4:
                    $poSize = PoSizes::where('po_id', $po_details->id)
                        ->where('size', $pi->size)
                        ->where('color', $firstColor)
                        ->first();
                    if ($poSize) {
                        $unit_price = $poSize->unit_price ?: $unit_price;
                        $hsn_code = $poSize->hsn_code ?? '';
                        $uom = $poSize->uom ?? 'PCS';
                    }
                    if ($itm) {
                        $unit_price = $unit_price ?: floatval($itm->unit_price);
                        $hsn_code = $hsn_code ?: $itm->hsn_code;
                        $uom = $uom ?: $itm->uom;
                        $description = $itm->part_description ?? '';
                        $style = $itm->article_number ?? '';
                    }
                    break;

                case 2:
                case 3:
                    if ($itm) {
                        $unit_price = floatval($itm->unit_price ?? 0);
                        $hsn_code = $itm->hsn_code ?? '';
                        $uom = $itm->uom ?? 'PCS';
                        if ($vendor->id === 2) {
                            $description = $itm->type;
                            $style = $itm->article_number;
                        } else {
                            $description = $itm->style_description;
                            $style = $itm->article_number;
                        }
                    }
                    break;

                case 8:
                    $dmartMeta = $this->getDmartItemMeta($po_details, $articleInfo);
                    $description = $dmartMeta['description'];
                    $style = $dmartMeta['style'];
                    $hsn_code = $dmartMeta['hsn_code'];
                    $uom = $dmartMeta['uom'];
                    $unit_price = $dmartMeta['unit_price'];
                    break;

                case 9:
                    $rrMeta = $this->getRareRabbitItemMeta($po_details, $articleInfo, $itm);
                    $description = $rrMeta['description'];
                    $style = $rrMeta['style'];
                    $hsn_code = $rrMeta['hsn_code'];
                    $uom = $rrMeta['uom'];
                    $unit_price = $rrMeta['unit_price'];
                    break;

                default:
                    $description = $articleInfo['Article description'] ?? '';
                    $style = $articleInfo['ARTICLE'] ?? '';
                    break;
            }

            // Fallback hsn_code
            if (empty($hsn_code) && $itm) {
                $hsn_code = $itm->hsn_code;
                $uom = $itm->uom;
            }

            // Compute amounts
            $amount = $pi->total_quantity * $unit_price;
            $discountPct = $vendor->discount ?? 0;
            $discountAmount = ($amount * $discountPct) / 100;
            $taxableValue = $amount - $discountAmount;
            $igstAmount = ($taxableValue * $invoiceGstRate) / 100;

            $detailedItems[] = [
                'description' => $description . ', ' . $pi->size,
                'hsn_code' => $hsn_code,
                'style' => $style,
                'colors' => $pi->colors,
                'size' => $pi->size,
                'carton_counts' => $pi->carton_counts,
                'unit' => $uom,
                'qty' => $pi->total_quantity,
                'rate' => $unit_price,
                'amount' => $amount,
                'discount' => $discountAmount,
                'taxable_value' => $taxableValue,
                'igst_rate' => $invoiceGstRate,
                'igst_amount' => $igstAmount,
            ];
        }

        // Calculate totals
        $totalQty = $packedItems->sum('total_quantity');
        $totalAmount = in_array($vendor->id, [8, 9], true)
            ? collect($detailedItems)->sum('amount')
            : ($totalQty * $poUnitPrice);
        $discountPct = $vendor->discount ?? 0;
        $totalDiscount = ($totalAmount * $discountPct) / 100;
        $totalTaxable = $totalAmount - $totalDiscount;
        $totalTaxAmount = ($totalTaxable * $invoiceGstRate) / 100;
        $finalAmount = $totalTaxable + $totalTaxAmount;

        // Get additional details
        $billTo = json_decode($invoice->bill_to_details, true) ?: [];
        $shipTo = json_decode($invoice->ship_to_details, true) ?: [];
        $transpDet = json_decode($invoice->transporter_details, true) ?: [];

        // Get state names
        if (!empty($billTo['billed_state'])) {
            $bs = StateMaster::find($billTo['billed_state']);
            $billTo['billed_state_name'] = $bs->name ?? null;
            $billTo['billed_state_code'] = $bs->code ?? null;
        }
        if (!empty($shipTo['shipped_state'])) {
            $ss = StateMaster::find($shipTo['shipped_state']);
            $shipTo['shipped_state_name'] = $ss->name ?? null;
            $shipTo['shipped_state_code'] = $ss->code ?? null;
        }
        if (!empty($transpDet['transport_name'])) {
            $tp = TransportMaster::find($transpDet['transport_name']);
            $transpDet['transport_name_display'] = $tp->name ?? null;
        }

        return [
            'ref_no' => $invoice->ref_no,
            'inv_date' => $invoice->inv_date,
            'da_no' => $invoice->da_no,
            'po_num' => $po_details->po_num,
            'vendor' => $vendor,
            'total_qty' => $totalQty,
            'total_cartons' => $totalCartonsInInvoice,
            'total_amount' => $totalAmount,
            'total_discount' => $totalDiscount,
            'total_taxable' => $totalTaxable,
            'total_tax_amount' => $totalTaxAmount,
            'final_amount' => $finalAmount,
            'gst_rate' => $invoiceGstRate,
            'bill_to_details' => $billTo,
            'ship_to_details' => $shipTo,
            'transporter_details' => $transpDet,
            'business_settings' => $businessSettings,
            'packed_items' => $packedItems,
            'detailed_items' => $detailedItems,
            'article_info' => $articleInfo
        ];
    }

    public function delete(Request $request)
    {
        $invoiceId = $request->input('id');

        try {
            DB::beginTransaction();

            $invoice = InvoiceMaster::where('status', '!=', 2)->find($invoiceId);
            if (!$invoice) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invoice not found.'
                ], 404);
            }

            // Extract pack_ids associated with this invoice
            $packIds = array_filter(array_map('trim', explode(',', $invoice->pack_ids ?? '')));

            if (!empty($packIds)) {
                // Fetch the packing lists in ascending order of ID
                $packingLists = PackingListMaster::whereIn('id', $packIds)
                    ->where('status', '!=', 2)
                    ->orderBy('id', 'asc')
                    ->get();

                if ($packingLists->isNotEmpty()) {
                    if ($packingLists->count() === 1) {
                        // Single packing list -> set pack_status to 0 (in progress / open for packing & editing)
                        $packingLists->first()->update(['pack_status' => 0]);
                    } else {
                        // Multiple packing lists:
                        // The most recent packing list (last one) -> pack_status = 0 (can add carton & change qty for it alone)
                        // Earlier packing lists -> pack_status = 1 (completed)
                        $recentPackingList = $packingLists->last();
                        $recentPackingList->update(['pack_status' => 0]);

                        $otherPackingLists = $packingLists->slice(0, $packingLists->count() - 1);
                        $otherPackingListIds = $otherPackingLists->pluck('id')->toArray();

                        if (!empty($otherPackingListIds)) {
                            PackingListMaster::whereIn('id', $otherPackingListIds)->update(['pack_status' => 1]);
                        }
                    }
                }
            }

            // Soft-delete invoice history and invoice record based on status
            InvoiceHistoryMaster::where('invoice_id', $invoice->id)->update(['status' => 2]);
            $invoice->status = 2;
            $invoice->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Invoice deleted successfully. Packing list status has been updated to allow more packing.'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete invoice: ' . $e->getMessage()
            ], 500);
        }
    }
}

