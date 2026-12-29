<?php

namespace App\Http\Controllers;

use App\Models\FamPayEmailReceipt;
use App\Models\Order;
use App\Models\User;
use App\Services\MerchantEntitlements;
use App\Services\OrderService;
use App\Services\WebhookHistoryService;
use App\Services\WebhookOutboxService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function index(Request $request, ?User $merchant = null)
    {
        abort_if($merchant && $merchant->role !== 'merchant', 404);
        $owner = $merchant ?? $request->user();
        $environment = $request->query('environment') === Order::SANDBOX ? Order::SANDBOX : Order::LIVE;
        $query = $owner->orders()->where('environment', $environment)->with('paymentAccount')->latest();

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($search = $request->query('q')) {
            $query->where(fn ($q) => $q->where('order_no', $search)
                ->orWhere('client_order_id', $search)
                ->orWhere('utr', $search));
        }

        $counts = $owner->orders()
            ->where('environment', $environment)
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('orders.index', [
            'merchantPreview' => $merchant,
            'orders' => $query->paginate(20)->withQueryString(),
            'counts' => $counts,
            'environment' => $environment,
        ]);
    }

    public function create(Request $request)
    {
        return view('orders.create', [
            'accounts' => $request->user()->paymentAccounts()->where('is_active', true)->get(),
        ]);
    }

    /**
     * Create a payment link by hand from the dashboard (no API needed).
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:100000'],
            'payment_account_id' => ['nullable', 'integer'],
            'customer_name' => ['nullable', 'string', 'max:100'],
            'customer_mobile' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:50'],
        ]);

        $order = $this->orders->create($request->user(), $data);

        return redirect()->route('orders.show', $order)
            ->with('status', 'Payment link created. Share it with your customer.');
    }

    public function show(Request $request, Order $order)
    {
        // Admin can view any order (read-only); merchants see only their own.
        $this->authorizeView($request, $order);

        $order->load('paymentAccount');
        $days = $request->user()->isAdmin() ? null : app(MerchantEntitlements::class)->value($request->user(), 'webhook_history_days');
        $since = $days === null ? null : now()->subDays((int) $days);
        $order->setRelation('webhookLogs', app(WebhookHistoryService::class)->getAllLogsForOrder($order, $since));

        $readOnly = ($request->user()->isAdmin() && $order->user_id !== $request->user()->id)
            || $order->environment === Order::SANDBOX;

        $unmatchedFamPayReceipts = collect();
        if (! $readOnly && $order->paymentAccount?->provider === 'fampay_email'
            && in_array($order->status, [Order::PENDING, Order::EXPIRED], true)) {
            $sinceUtc = ($order->created_at ? $order->created_at->copy()->subMinutes(10) : now()->subHours(24))->utc();
            $unmatchedFamPayReceipts = FamPayEmailReceipt::query()
                ->where('payment_account_id', $order->payment_account_id)
                ->whereNull('matched_order_id')
                ->where('occurred_at', '>=', $sinceUtc->toDateTimeString())
                ->latest('id')
                ->limit(10)
                ->get();
        }

        return view('orders.show', [
            'order' => $order,
            'readOnly' => $readOnly,
            'unmatchedFamPayReceipts' => $unmatchedFamPayReceipts,
        ]);
    }

    public function recheck(Request $request, Order $order)
    {
        $this->authorizeOwnerOnly($request, $order);
        $order = $this->orders->check($order);

        return back()->with('status', "Status: {$order->status}");
    }

    /**
     * Manual confirmation after the merchant finds the UTR in their bank/UPI app.
     */
    public function markPaid(Request $request, Order $order)
    {
        $this->authorizeOwnerOnly($request, $order);

        return back()->withErrors(['utr' => 'Merchant-side manual payment confirmation is disabled. Use provider verification or administrator review.']);
    }

    public function approveUtr(Request $request, Order $order)
    {
        $this->authorizeOwnerOnly($request, $order);
        if ($request->has('bank_utr')) {
            $request->merge(['bank_utr' => preg_replace('/\s+/', '', (string) $request->input('bank_utr'))]);
        }
        $data = $request->validate([
            'bank_utr' => ['required', 'string', 'regex:/^\d{12}$/'],
            'received_amount' => ['required', 'numeric', 'min:0.01'],
        ], [
            'bank_utr.regex' => 'The bank-verified UTR must be the 12-digit number from your bank statement.',
        ]);

        $this->orders->approveCustomerUtr($order, $data['bank_utr'], (float) $data['received_amount']);

        return back()->with('status', 'Payment verified from bank statement and marked as paid.');
    }

    public function rejectUtr(Request $request, Order $order)
    {
        $this->authorizeOwnerOnly($request, $order);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:150']]);

        $order = $this->orders->rejectCustomerUtr($order, $data['reason'] ?? null);

        return back()->with('status', $order->status === Order::PENDING
            ? 'UTR rejected. The customer can check and submit again.'
            : 'UTR rejected. No attempts left, so the order is now expired.');
    }

    public function confirmFamPayReceipt(Request $request, Order $order, FamPayEmailReceipt $receipt)
    {
        $this->authorizeOwnerOnly($request, $order);

        DB::transaction(function () use ($order, $receipt) {
            User::whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $lockedReceipt = FamPayEmailReceipt::whereKey($receipt->id)->lockForUpdate()->firstOrFail();

            if ($locked->environment !== Order::LIVE
                || ! in_array($locked->status, [Order::PENDING, Order::EXPIRED], true)
                || $locked->payment_account_id !== $lockedReceipt->payment_account_id) {
                throw ValidationException::withMessages(['order' => 'This FamPay receipt cannot be matched to this order.']);
            }

            if ($lockedReceipt->matched_order_id !== null) {
                throw ValidationException::withMessages(['order' => 'This FamPay receipt has already been matched to an order.']);
            }

            $this->orders->ensureUtrUnused($locked, $lockedReceipt->utr);

            $locked->forceFill([
                'status' => Order::PAID,
                'utr' => $lockedReceipt->utr,
                'provider_txn_id' => $lockedReceipt->provider_txn_id,
                'provider_response' => [
                    'fampay_receipt_id' => $lockedReceipt->id,
                    'matched_manually_from_receipt' => true,
                    'received_amount' => (string) $lockedReceipt->amount,
                ],
                'verified_by' => 'provider',
                'paid_at' => Carbon::instance($lockedReceipt->occurred_at),
                'review_note' => null,
            ])->save();

            $lockedReceipt->update([
                'matched_order_id' => $locked->id,
                'matched_at' => now('UTC'),
            ]);

            app(WebhookOutboxService::class)->record($locked, 'order.paid');
        });

        return back()->with('status', 'FamPay email receipt matched and order marked as paid.');
    }

    // ── Authorization helpers ─────────────────────────────────────────────────

    /**
     * View (read-only) access: merchant owner OR any admin.
     */
    private function authorizeView(Request $request, Order $order): void
    {
        abort_unless(
            $order->user_id === $request->user()->id || $request->user()->isAdmin(),
            404
        );
    }

    /**
     * Write access: merchant owner ONLY. Admins cannot mutate orders.
     */
    private function authorizeOwnerOnly(Request $request, Order $order): void
    {
        abort_unless($order->user_id === $request->user()->id, 404);
    }
}
