<?php

namespace App\Http\Controllers;

use App\Models\ServiceJob;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\LoyaltyLedger;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Carbon\Carbon;

class ServiceController extends Controller
{
    private function ensureJobCardNumberColumn()
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        try {
            if (Schema::hasTable('service_jobs') && !Schema::hasColumn('service_jobs', 'job_card_number')) {
                Schema::table('service_jobs', function (Blueprint $table) {
                    $table->string('job_card_number', 50)->nullable()->after('id')->index();
                });
                DB::table('service_jobs')->whereNull('job_card_number')->update([
                    'job_card_number' => DB::raw('id')
                ]);
            }
            if (Schema::hasTable('service_jobs') && !Schema::hasColumn('service_jobs', 'is_deleted')) {
                Schema::table('service_jobs', function (Blueprint $table) {
                    $table->boolean('is_deleted')->default(false)->after('billing_invoice_id')->index();
                    $table->timestamp('deleted_at')->nullable()->after('is_deleted');
                    $table->unsignedBigInteger('deleted_by')->nullable()->after('deleted_at');
                });
            }
        } catch (\Exception $e) {
            \Log::warning('Could not ensure service_jobs.job_card_number column: ' . $e->getMessage());
        }
    }

    public function index(Request $request)
    {
        $this->ensureJobCardNumberColumn();

        $query = ServiceJob::with(['customer', 'watch'])
            ->where('is_deleted', $request->boolean('bin'));

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('search') && trim($request->search) !== '') {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('id', 'like', "%{$search}%")
                  ->orWhere('job_card_number', 'like', "%{$search}%")
                  ->orWhere('watch_id', 'like', "%{$search}%")
                  ->orWhere('issue_reported', 'like', "%{$search}%")
                  ->orWhereHas('customer', function($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                  });
            });
        }

        return response()->json(
            $query->orderBy('created_at', 'desc')->orderBy('id', 'asc')->get()
        );
    }

    public function store(Request $request)
    {
        $this->ensureJobCardNumberColumn();

        $isBatch = $request->has('watches') && is_array($request->watches) && count($request->watches) > 0;

        if ($isBatch) {
            $request->validate([
                'customer_id' => 'nullable|exists:customers,id',
                'customer_phone' => 'required_without:customer_id|string',
                'customer_name' => 'nullable|string',
                'received_date' => 'nullable|date',
                'watches' => 'required|array|min:1',
                'watches.*.watch_id' => 'nullable|exists:watches,id',
                'watches.*.watch_details' => 'nullable|array',
                'watches.*.issue_reported' => 'required|string',
                'watches.*.drop_off_condition' => 'nullable|string',
                'watches.*.estimated_cost' => 'nullable|numeric|min:0',
                'watches.*.expected_delivery_date' => 'nullable|date',
            ]);
        } else {
            $request->validate([
                'customer_id' => 'nullable|exists:customers,id',
                'customer_phone' => 'required_without:customer_id|string',
                'customer_name' => 'nullable|string',
                'watch_id' => 'nullable|exists:watches,id',
                'watch_details' => 'nullable|array',
                'issue_reported' => 'required|string',
                'drop_off_condition' => 'nullable|string',
                'estimated_cost' => 'nullable|numeric|min:0',
                'expected_delivery_date' => 'nullable|date',
                'job_card_number' => 'nullable|string',
            ]);
        }

        $user = $request->user();

        return DB::transaction(function () use ($request, $user, $isBatch) {
            $customerId = $request->customer_id;
            if (!$customerId && $request->customer_phone) {
                $customer = Customer::firstOrCreate(
                    ['phone' => $request->customer_phone],
                    ['name' => $request->customer_name ?: 'Walk-in Customer']
                );
                $customerId = $customer->id;
            }

            $settings = Setting::first();
            $prefix = trim($settings->job_card_prefix ?? 'JC');
            if ($prefix === '') {
                $prefix = 'JC';
            }

            // Use explicit shared job_card_number if provided for sequential multi-item calls, otherwise allocate a new one
            $jobCardNo = $request->job_card_number;
            if (!$jobCardNo) {
                $existingRows = ServiceJob::where('id', 'like', $prefix . '-%')
                    ->orWhere('job_card_number', 'like', $prefix . '-%')
                    ->lockForUpdate()
                    ->get(['id', 'job_card_number']);

                $maxNum = 0;
                $pattern = '/^' . preg_quote($prefix, '/') . '-(\d+)/';
                foreach ($existingRows as $row) {
                    foreach ([$row->job_card_number, $row->id] as $val) {
                        if ($val && preg_match($pattern, $val, $matches)) {
                            $num = (int) $matches[1];
                            if ($num > $maxNum) {
                                $maxNum = $num;
                            }
                        }
                    }
                }

                $nextNum = $maxNum + 1;
                do {
                    $jobCardNo = $prefix . '-' . str_pad($nextNum, 4, '0', STR_PAD_LEFT);
                    $exists = ServiceJob::where('job_card_number', $jobCardNo)
                        ->orWhere('id', $jobCardNo)
                        ->orWhere('id', 'like', $jobCardNo . '-%')
                        ->exists();
                    if ($exists) {
                        $nextNum++;
                    }
                } while ($exists);
            }

            $watchItems = $isBatch ? $request->watches : [[
                'watch_id' => $request->watch_id,
                'watch_details' => $request->watch_details,
                'issue_reported' => $request->issue_reported,
                'drop_off_condition' => $request->drop_off_condition,
                'estimated_cost' => $request->estimated_cost,
                'expected_delivery_date' => $request->expected_delivery_date,
            ]];

            $totalWatches = count($watchItems);
            $createdJobs = [];

            foreach ($watchItems as $idx => $item) {
                if ($totalWatches > 1) {
                    $itemId = $jobCardNo . '-' . ($idx + 1);
                } elseif ($request->job_card_number) {
                    $existingInGroup = ServiceJob::where('job_card_number', $jobCardNo)->count();
                    $itemId = $existingInGroup > 0 ? ($jobCardNo . '-' . ($existingInGroup + 1)) : $jobCardNo;
                } else {
                    $itemId = $jobCardNo;
                }

                // Collision safety check
                $suffix = $idx + 1;
                while (ServiceJob::where('id', $itemId)->exists()) {
                    $suffix++;
                    $itemId = $jobCardNo . '-' . $suffix;
                }

                $watchDetails = $item['watch_details'] ?? null;
                if (empty($item['watch_id']) && !$watchDetails && (!empty($item['brand']) || !empty($item['model']))) {
                    $watchDetails = [
                        'brand' => $item['brand'] ?? 'Watch',
                        'model' => $item['model'] ?? '',
                        'gender' => $item['gender'] ?? 'Unisex',
                    ];
                }

                $job = ServiceJob::create([
                    'id' => $itemId,
                    'job_card_number' => $jobCardNo,
                    'customer_id' => $customerId,
                    'watch_id' => $item['watch_id'] ?? null,
                    'watch_details' => $watchDetails,
                    'issue_reported' => $item['issue_reported'],
                    'drop_off_condition' => $item['drop_off_condition'] ?? null,
                    'estimated_cost' => $item['estimated_cost'] ?? null,
                    'expected_delivery_date' => $item['expected_delivery_date'] ?? null,
                    'status' => 'received',
                    'created_by' => $user->id,
                ]);

                $createdJobs[] = $job->load(['customer', 'watch']);
            }

            return response()->json([
                'message' => 'Job Card registered successfully',
                'job_card_number' => $jobCardNo,
                'job' => $createdJobs[0],
                'jobs' => $createdJobs,
            ], 201);
        });
    }

    public function show($id)
    {
        $job = ServiceJob::with(['customer', 'watch', 'user'])->findOrFail($id);
        return response()->json($job);
    }

    public function update(Request $request, $id)
    {
        $this->ensureJobCardNumberColumn();
        $job = ServiceJob::findOrFail($id);

        if ($job->status === 'delivered' || !empty($job->billing_invoice_id)) {
            return response()->json([
                'message' => 'Cannot edit a watch that has already been delivered and billed.'
            ], 400);
        }

        $request->validate([
            'watch_id' => 'nullable|exists:watches,id',
            'watch_details' => 'nullable|array',
            'issue_reported' => 'required|string',
            'drop_off_condition' => 'nullable|string',
            'estimated_cost' => 'nullable|numeric|min:0',
            'expected_delivery_date' => 'nullable|date',
        ]);

        $job->watch_id = $request->watch_id;
        $job->watch_details = $request->watch_id ? null : $request->watch_details;
        $job->issue_reported = $request->issue_reported;
        $job->drop_off_condition = $request->drop_off_condition;
        $job->estimated_cost = $request->estimated_cost;
        $job->expected_delivery_date = $request->expected_delivery_date;
        $job->save();

        ActivityLog::log(
            $request->user()->id,
            'UPDATE',
            'Service',
            "Updated Job Card watch item {$job->id}"
        );

        return response()->json([
            'message' => 'Job Card updated successfully',
            'job' => $job->load(['customer', 'watch'])
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $this->ensureJobCardNumberColumn();
        $job = ServiceJob::findOrFail($id);

        if ($job->status === 'delivered' || !empty($job->billing_invoice_id)) {
            return response()->json([
                'message' => 'Cannot delete a watch that has already been delivered and billed.'
            ], 400);
        }

        $jcNo = $job->job_card_number ?: $job->id;
        $job->is_deleted = true;
        $job->deleted_at = Carbon::now();
        $job->deleted_by = $request->user()->id;
        $job->save();

        ActivityLog::log(
            $request->user()->id,
            'DELETE',
            'Service',
            "Moved watch item {$id} from Job Card {$jcNo} to Bin"
        );

        return response()->json([
            'message' => "Watch item {$id} moved to Bin."
        ]);
    }

    public function destroyCard(Request $request, $jobCardNo)
    {
        $this->ensureJobCardNumberColumn();
        $jobs = ServiceJob::where(function ($q) use ($jobCardNo) {
                $q->where('job_card_number', $jobCardNo)->orWhere('id', $jobCardNo);
            })
            ->where('is_deleted', false)
            ->get();

        if ($jobs->isEmpty()) {
            return response()->json(['message' => 'Job Card not found.'], 404);
        }

        foreach ($jobs as $j) {
            if ($j->status === 'delivered' || !empty($j->billing_invoice_id)) {
                return response()->json([
                    'message' => 'Cannot delete this Job Card because one or more watches are already delivered and billed.'
                ], 400);
            }
        }

        DB::transaction(function () use ($jobs, $request, $jobCardNo) {
            $now = Carbon::now();
            $userId = $request->user()->id;
            foreach ($jobs as $j) {
                $j->is_deleted = true;
                $j->deleted_at = $now;
                $j->deleted_by = $userId;
                $j->save();
            }
            ActivityLog::log(
                $userId,
                'DELETE',
                'Service',
                "Moved Job Card {$jobCardNo} ({$jobs->count()} watch(es)) to Bin"
            );
        });

        return response()->json([
            'message' => "Job Card {$jobCardNo} moved to Bin."
        ]);
    }

    public function restore(Request $request, $id)
    {
        $this->ensureJobCardNumberColumn();
        $job = ServiceJob::findOrFail($id);

        $job->is_deleted = false;
        $job->deleted_at = null;
        $job->deleted_by = null;
        $job->save();

        ActivityLog::log(
            $request->user()->id,
            'UPDATE',
            'Service',
            "Restored watch item {$id} from Bin"
        );

        return response()->json([
            'message' => "Watch item {$id} restored.",
            'job' => $job->load(['customer', 'watch'])
        ]);
    }

    public function restoreCard(Request $request, $jobCardNo)
    {
        $this->ensureJobCardNumberColumn();
        $jobs = ServiceJob::where(function ($q) use ($jobCardNo) {
                $q->where('job_card_number', $jobCardNo)->orWhere('id', $jobCardNo);
            })
            ->where('is_deleted', true)
            ->get();

        if ($jobs->isEmpty()) {
            return response()->json(['message' => 'Deleted Job Card not found in Bin.'], 404);
        }

        DB::transaction(function () use ($jobs, $request, $jobCardNo) {
            foreach ($jobs as $j) {
                $j->is_deleted = false;
                $j->deleted_at = null;
                $j->deleted_by = null;
                $j->save();
            }
            ActivityLog::log(
                $request->user()->id,
                'UPDATE',
                'Service',
                "Restored Job Card {$jobCardNo} ({$jobs->count()} watch(es)) from Bin"
            );
        });

        return response()->json([
            'message' => "Job Card {$jobCardNo} restored."
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        $job = ServiceJob::findOrFail($id);
        $request->validate([
            'status' => 'required|in:received,in_repair,ready,delivered',
            'actual_cost' => 'nullable|numeric|min:0',
            'billing_invoice_id' => 'nullable|string',
        ]);

        $job->status = $request->status;

        if ($request->status === 'delivered') {
            $job->actual_delivery_date = Carbon::now()->toDateString();
        }

        if ($request->has('actual_cost')) {
            $job->actual_cost = $request->actual_cost;
        }

        if ($request->has('billing_invoice_id')) {
            $job->billing_invoice_id = $request->billing_invoice_id;
        }

        $job->save();

        return response()->json([
            'message' => 'Job status updated successfully',
            'job' => $job
        ]);
    }

    public function addBill(Request $request)
    {
        $request->validate([
            'job_id' => 'required|exists:service_jobs,id',
            'actual_cost' => 'required|numeric|min:0',
            'payment_mode' => 'required|string',
            'invoice_type' => 'nullable|string|in:gst,non-gst', // Fix #11: Accept GST or non-GST
        ]);

        try {
            return DB::transaction(function () use ($request) {
                $job = ServiceJob::findOrFail($request->job_id);

                // If this job has already been delivered and billed, return existing invoice to avoid 500 error on duplicate delivery
                if ($job->status === 'delivered' && $job->billing_invoice_id) {
                    $existingSale = Sale::with(['customer', 'items.watch'])->find($job->billing_invoice_id);
                    if ($existingSale) {
                        return response()->json([
                            'message' => 'Job already billed and delivered.',
                            'id' => $existingSale->id,
                            'sale' => $existingSale,
                            'job' => $job
                        ]);
                    }
                }

                $user = $request->user();

                // Determine prefix based on invoice_type (GST or Non-GST) and Setting
                $settings = \App\Models\Setting::first();
                $isGst = ($request->invoice_type === 'gst');
                $gstPrefix = $settings->gst_invoice_prefix ?? 'ST-GST';
                $nongstPrefix = $settings->nongst_invoice_prefix ?? 'ST-RETL';
                $prefix = $isGst ? "{$gstPrefix}-" : "{$nongstPrefix}-";

                // Generate unique sequential invoice number
                $rows = DB::select("SELECT MAX(CAST(SUBSTRING(id, LENGTH(?) + 1) AS UNSIGNED)) AS max_id FROM sales WHERE id LIKE ? FOR UPDATE", [$prefix, $prefix . '%']);
                $nextNum = 1;
                if ($rows && $rows[0]->max_id !== null) {
                    $nextNum = ((int) $rows[0]->max_id) + 1;
                }
                
                // Extra guard against duplicate primary keys: iterate until unused ID is found
                do {
                    $invoiceId = $prefix . str_pad($nextNum, 4, '0', STR_PAD_LEFT);
                    $exists = Sale::where('id', $invoiceId)->exists();
                    if ($exists) {
                        $nextNum++;
                    }
                } while ($exists);

                $netAmount = (double) $request->actual_cost;
                $gstAmount = 0.00;
                $subtotal = $netAmount;

                // If GST invoice is requested, calculate GST (18% standard service GST rate SAC 998729)
                // Note: Retail invoices are tax-inclusive where subtotal = netAmount, and gst_amount is extracted
                if ($isGst && $netAmount > 0) {
                    $taxableBase = round($netAmount / 1.18, 2);
                    $gstAmount = round($netAmount - $taxableBase, 2);
                    $subtotal = $netAmount;
                }

                $sale = Sale::create([
                    'id' => $invoiceId,
                    'customer_id' => $job->customer_id,
                    'user_id' => $user->id,
                    'invoice_type' => $isGst ? 'gst' : 'non-gst',
                    'invoice_date' => Carbon::now()->toDateString(),
                    'subtotal' => $subtotal,
                    'discount_amount' => 0.00,
                    'bill_discount_amount' => 0.00,
                    'gst_amount' => $gstAmount,
                    'points_redeemed' => 0,
                    'points_value' => 0.00,
                    'net_amount' => $netAmount,
                    'payment_mode' => strtolower($request->payment_mode),
                    'is_credit_sale' => false,
                    'notes' => 'Service & Repair delivery charges for Job Card ' . $job->id,
                ]);

                // Ensure a valid watch reference exists for SaleItem foreign key constraint
                $watchId = $job->watch_id;
                if (!$watchId) {
                    $watchId = 'SVC-' . $job->id;
                    $servicePurchase = \App\Models\Purchase::firstOrCreate(
                        ['invoice_number' => 'SERVICE-INTERNAL'],
                        [
                            'supplier_name' => 'Internal Service Department',
                            'purchase_date' => Carbon::now()->toDateString(),
                            'total_amount' => 0.00,
                            'payment_status' => 'paid',
                            'remarks' => 'Internal placeholder purchase for service delivery billing'
                        ]
                    );

                    $brandName = !empty($job->watch_details['brand']) ? $job->watch_details['brand'] : 'Watch Service';
                    $modelName = !empty($job->watch_details['model']) ? $job->watch_details['model'] : ('Repair (JC: ' . $job->id . ')');

                    // If watch already exists from previous billing attempt, update it; otherwise create it
                    \App\Models\Watch::updateOrCreate(
                        ['id' => $watchId],
                        [
                            'purchase_id' => $servicePurchase->id,
                            'brand' => $brandName,
                            'model' => $modelName,
                            'category' => 'Service',
                            'gender' => $job->watch_details['gender'] ?? 'Unisex',
                            'movement_type' => 'Service',
                            'mrp' => $netAmount,
                            'discount_percent' => 0.00,
                            'cost_price' => 0.00,
                            'selling_price' => $netAmount,
                            'gst_rate' => $isGst ? 18.00 : 0.00,
                            'status' => 'delivered',
                            'hsn_code' => '998729'
                        ]
                    );
                }

                \App\Models\SaleItem::create([
                    'sale_id' => $invoiceId,
                    'watch_id' => $watchId,
                    'price_sold' => $netAmount,
                    'discount_amount' => 0.00,
                    'cost_price' => 0.00,
                    'gst_rate' => $isGst ? 18.00 : 0.00,
                    'gst_amount' => $gstAmount,
                ]);

                // Update the Service Job Card
                $job->status = 'delivered';
                $job->actual_cost = $request->actual_cost;
                $job->actual_delivery_date = Carbon::now()->toDateString();
                $job->billing_invoice_id = $invoiceId;
                $job->save();

                // Credit Loyalty Points to Customer
                $customer = $job->customer;
                if ($customer) {
                    $earnRate = (int) ($settings->loyalty_earn_rate ?? 1);
                    $pointsEarned = floor($request->actual_cost / 100) * max(1, $earnRate);
                    if ($pointsEarned > 0) {
                        $customer->points_balance += $pointsEarned;
                        $customer->save();

                        LoyaltyLedger::create([
                            'customer_id' => $customer->id,
                            'points_earned' => $pointsEarned,
                            'points_redeemed' => 0,
                            'transaction_type' => 'purchase',
                            'reference_id' => $invoiceId,
                            'remarks' => 'Points earned on service invoice ' . $invoiceId,
                        ]);
                    }
                }

                return response()->json([
                    'message' => 'Service billed and delivered successfully',
                    'id' => $invoiceId,
                    'sale' => $sale->load(['customer', 'items.watch']),
                    'job' => $job
                ]);
            });
        } catch (\Exception $e) {
            \Log::error('Service addBill delivery error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return response()->json([
                'message' => 'Delivery error: ' . $e->getMessage()
            ], 500);
        }
    }
}
