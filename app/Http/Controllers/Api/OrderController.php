<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Inventory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Services\NotificationService;

class OrderController extends Controller
{
    // Every order status, in the order the filter tabs show them
    private const STATUSES = [
        'pending', 'confirmed', 'packed', 'shipped', 'delivered', 'returned', 'cancelled',
    ];

    // GET /api/orders
    //
    // One page of the seller's orders, newest first, plus the number of orders
    // in each status (for the filter tabs).
    //
    //   ?page=2            which page (default 1)
    //   ?per_page=20       page size, 1-100 (default 20)
    //   ?status=shipped    only that status (omit or "all" for everything)
    //   ?search=...        matches the order number ("23", "0023", "CF-0023",
    //                      "#cf-23"), the customer's name, or their phone
    //
    // Filtering and searching happen here, in the database, so a seller with
    // hundreds of orders can find any of them - not just the newest page.
    public function index(Request $request)
    {
        $request->validate([
            'status'   => ['nullable', Rule::in(array_merge(['all'], self::STATUSES))],
            'search'   => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $businessId = $request->user()->business->id;
        $perPage    = (int) $request->input('per_page', 20);
        $status     = $request->input('status');
        $search     = trim((string) $request->input('search', ''));

        $query = Order::where('business_id', $businessId)
            ->with(['customer', 'items.variant.product']);

        if ($status && $status !== 'all') {
            $query->where('order_status', $status);
        }

        if ($search !== '') {
            $this->applyOrderSearch($query, $search);
        }

        // created_at alone is not enough: orders made in the same second would
        // swap places between pages. The id breaks the tie, so paging never
        // skips or repeats an order.
        $page = $query->latest()->orderByDesc('id')->paginate($perPage);

        // Tab badges: counts for the whole business (not narrowed by search)
        $counts = Order::where('business_id', $businessId)
            ->select('order_status', DB::raw('COUNT(*) as total'))
            ->groupBy('order_status')
            ->pluck('total', 'order_status');

        $statusCounts = ['all' => (int) $counts->sum()];
        foreach (self::STATUSES as $s) {
            $statusCounts[$s] = (int) ($counts[$s] ?? 0);
        }

        return response()->json(
            array_merge($page->toArray(), ['status_counts' => $statusCounts])
        );
    }

    // Limit a query to orders matching what the seller typed in the search box
    private function applyOrderSearch($query, string $search): void
    {
        // "#CF-0023" / "cf-23" / "0023" all mean order 23: strip the "#",
        // spaces and "CF-", then leading zeros, as the order list shows ids
        // as "CF-0023"
        $number = preg_replace('/^0+/', '', preg_replace('/^cf-?/i', '', preg_replace('/[#\s]/', '', $search)));

        // A literal % or _ typed by the seller must not act as a wildcard. "!"
        // is the escape character because "ESCAPE '!'" behaves the same on
        // MySQL and SQLite (a backslash does not).
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';

        $query->where(function ($q) use ($like, $number) {
            $q->whereHas('customer', function ($c) use ($like) {
                $c->whereRaw("customers.name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("customers.phone LIKE ? ESCAPE '!'", [$like]);
            });

            if ($number !== '' && ctype_digit($number)) {
                $q->orWhereRaw('CAST(orders.id AS CHAR) LIKE ?', ['%' . $number . '%']);
            }
        });
    }

    public function store(Request $request)
    {
        $businessId = $request->user()->business->id;

        // The customer and every product variant must belong to THIS seller.
        // A bare `exists:` would let one seller order against another seller's
        // customer or product — and deduct that seller's stock.
        $request->validate([
            'customer_id' => [
                'required',
                Rule::exists('customers', 'id')->where('business_id', $businessId),
            ],
            'items'                      => 'required|array|min:1',
            'items.*.product_variant_id' => [
                'required',
                Rule::exists('product_variants', 'id')->where(
                    fn($q) => $q->whereIn(
                        'product_id',
                        fn($sub) => $sub->select('id')->from('products')
                            ->where('business_id', $businessId)
                    )
                ),
            ],
            'items.*.quantity'           => 'required|integer|min:1',
            'items.*.unit_price'         => 'required|numeric|min:0',
            'items.*.subtotal'           => 'required|numeric|min:0',
        ]);

        return DB::transaction(function () use ($request, $businessId) {

            // ── STOCK VALIDATION BEFORE ANYTHING ──────────────────────────────
            // Check every variant has enough stock before creating the order
            // This prevents the UNSIGNED integer SQL error from going negative
            // Runs BEFORE any order rows are written so nothing is saved if
            // stock fails.
            //
            // Quantities are totalled per variant first: the same variant on
            // two lines (2 + 2) must be checked as 4, not as 2 twice.
            //
            // The inventory rows are locked (SELECT ... FOR UPDATE) until the
            // transaction ends, so two orders placed at the same moment can't
            // both read "3 left" and both succeed.
            $isPreorder = $request->boolean('is_preorder');

            $wanted = $isPreorder
                ? collect()
                : collect($request->items)
                ->groupBy('product_variant_id')
                ->map(fn($lines) => (int) $lines->sum('quantity'));

            $variants    = \App\Models\ProductVariant::with('product')
                ->whereIn('id', $wanted->keys())
                ->get()
                ->keyBy('id');
            $inventories = Inventory::whereIn('product_variant_id', $wanted->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy('product_variant_id');

            foreach ($wanted as $variantId => $requested) {
                $variant   = $variants->get($variantId);
                $available = (int) ($inventories->get($variantId)?->quantity ?? 0);

                if ($requested > $available) {
                    $productName  = $variant?->product?->name ?? 'Product';
                    $variantLabel = implode(' / ', array_filter([
                        $variant?->color,
                        $variant?->size,
                    ])) ?: 'Default';

                    // Throw friendly message — never expose SQL to seller
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => [
                            $available === 0
                                ? "{$productName} ({$variantLabel}) is out of stock. Please remove it from the order."
                                : "Only {$available} left in stock for {$productName} ({$variantLabel}). You tried to order {$requested}."
                        ]
                    ]);
                }
            }

            // ── CREATE ORDER ───────────────────────────────────────────────────
            // Calculate totals from items if not passed from frontend
            $subtotal = collect($request->items)
                ->sum(fn($i) => $i['unit_price'] * $i['quantity']);

            $discount      = (float) ($request->discount       ?? 0);
            $deliveryCharge = (float) ($request->delivery_charge ?? 0);
            $totalAmount   = $subtotal + $deliveryCharge - $discount;

            $order = Order::create([
                'business_id'       => $businessId,
                'customer_id'       => $request->customer_id,
                'order_status'      => 'pending',
                'payment_status'    => $request->payment_status  ?? 'unpaid',
                'payment_method'    => $request->payment_method  ?? null,
                'payment_reference' => $request->payment_reference ?? null,   // ← add
                'courier_name'      => $request->courier_name    ?? null,
                'source_channel'    => $request->source_channel  ?? null,
                'subtotal'          => $subtotal,
                'discount'          => $discount,
                'delivery_charge'   => $deliveryCharge,
                'total_amount'      => $totalAmount,
                'paid_amount'       => (float) ($request->paid_amount ?? 0),  // ← add
                'notes'             => $request->notes           ?? null,
                'is_preorder'       => $isPreorder,
            ]);

            // ── CREATE ITEMS + DEDUCT STOCK ────────────────────────────────────
            foreach ($request->items as $item) {
                $variantId = $item['product_variant_id'];

                $order->items()->create([
                    'product_variant_id' => $variantId,
                    'quantity'           => $item['quantity'],
                    'unit_price'         => $item['unit_price'],
                    'subtotal'           => $item['unit_price'] * $item['quantity'],
                ]);

                // Only deduct stock for real orders — pre-orders skip this
                if (!$isPreorder) {
                    // Safe to decrement now — stock was validated above
                    // Stock will never go negative because of the check above
                    Inventory::where('product_variant_id', $variantId)
                        ->decrement('quantity', $item['quantity']);
                }
            }

            return response()->json(
                $order->load(['customer', 'items.variant.product']),
                201
            );
        });
    }

    // GET /api/orders/{id}
    public function show(Request $request, Order $order)
    {
        if ($order->business_id !== $request->user()->business->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        return response()->json(
            $order->load(['customer', 'items.variant.product', 'delivery', 'payment'])
        );
    }

    // PUT /api/orders/{id}
    public function update(Request $request, Order $order)
    {
        if ($order->business_id !== $request->user()->business->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $order->update($request->only([
            'notes',
            'courier_name',
            'source_channel'
        ]));

        return response()->json($order->load(['customer', 'items.variant.product']));
    }

    // PATCH /api/orders/{id}/status
    public function updateStatus(Request $request, Order $order)
    {
        if ($order->business_id !== $request->user()->business->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $request->validate([
            'order_status' => 'required|in:pending,confirmed,packed,shipped,delivered,returned,cancelled',
        ]);

        $order->update(['order_status' => $request->order_status]);

        // Sync delivery status
        $delivery = $order->delivery;
        if ($delivery) {
            $deliveryStatusMap = [
                'shipped'   => 'pending',
                'delivered' => 'delivered',
                'returned'  => 'returned',
                'cancelled' => 'cancelled',
            ];
            if (isset($deliveryStatusMap[$request->order_status])) {
                $delivery->update([
                    'delivery_status' => $deliveryStatusMap[$request->order_status],
                    'delivered_at'    => $request->order_status === 'delivered'
                        ? now() : $delivery->delivered_at,
                ]);
            }
        }

        // Send email notification
        try {
            $order->load('customer');

            \Log::info('Attempting to send email', [
                'order_id'      => $order->id,
                'status'        => $request->order_status,
                'customer_email' => $order->customer?->email,
                'mail_host'     => config('mail.mailers.smtp.host'),
                'mail_port'     => config('mail.mailers.smtp.port'),
                'mail_username' => config('mail.mailers.smtp.username'),
                'mail_from'     => config('mail.from.address'),
            ]);

            $notificationService = new \App\Services\NotificationService();
            $notificationService->sendOrderEmail($order, $request->order_status);

            \Log::info('Email sent successfully', [
                'order_id' => $order->id,
                'status'   => $request->order_status,
            ]);
        } catch (\Exception $e) {
            \Log::error('Email send failed in updateStatus', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
                'trace'    => $e->getTraceAsString(),
            ]);
        }

        return response()->json($order);
    }

    // PATCH /api/orders/{id}/payment
    public function updatePayment(Request $request, Order $order)
    {
        if ($order->business_id !== $request->user()->business->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $request->validate([
            'payment_status'    => 'required|in:unpaid,partial,paid',
            'payment_method'    => 'nullable|string',
            'payment_reference' => 'nullable|string|max:191',
            'paid_amount'       => 'nullable|numeric|min:0',
        ]);

        // Work out how much has been paid.
        // If the seller marked it fully paid but didn't type an amount,
        // assume the whole order total was paid — saves them a step.
        $paidAmount = $request->paid_amount;
        if ($paidAmount === null) {
            $paidAmount = match ($request->payment_status) {
                'paid'   => $order->total_amount,
                'unpaid' => 0,
                default  => $order->paid_amount, // partial → keep existing
            };
        }

        $order->update([
            'payment_status'    => $request->payment_status,
            'payment_method'    => $request->payment_method,
            'payment_reference' => $request->payment_reference,
            'paid_amount'       => $paidAmount,
        ]);

        return response()->json($order);
    }

    // DELETE /api/orders/{id}
    public function destroy(Request $request, Order $order)
    {
        if ($order->business_id !== $request->user()->business->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $order->delete();

        return response()->json(['message' => 'Order deleted']);
    }
}
