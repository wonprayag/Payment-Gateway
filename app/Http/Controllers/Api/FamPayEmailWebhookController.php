<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FamPayEmailReceipt;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Services\OrderService;
use App\Services\Verifiers\FamPayEmailParser;
use App\Support\WebhookSignature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class FamPayEmailWebhookController extends Controller
{
    public function __construct(
        private readonly FamPayEmailParser $parser,
        private readonly OrderService $orders,
    ) {}

    public function ingest(Request $request, PaymentAccount $account): JsonResponse
    {
        if (! (bool) config('gateway.enable_fampay_email', true)
            || $account->provider !== 'fampay_email'
            || ! $account->is_active
            || ! $account->user?->is_active) {
            return response()->json(['message' => 'FamPay email receiver is inactive.'], 404);
        }

        $secret = (string) $account->credential('ingest_secret');
        if ($secret === '' || ! WebhookSignature::verify($request->getContent(), $request->header('X-Signature'), $secret)) {
            return response()->json(['message' => 'Invalid email webhook signature.'], 401);
        }

        $data = $request->validate([
            'message_id' => ['required', 'string', 'max:255'],
            'from' => ['required', 'string', 'max:255'],
            'subject' => ['nullable', 'string', 'max:500'],
            'body_text' => ['required_without:body_html', 'nullable', 'string', 'max:100000'],
            'body_html' => ['required_without:body_text', 'nullable', 'string', 'max:200000'],
            'authentication_results' => ['nullable', 'string', 'max:2000'],
            'received_at' => ['nullable', 'date'],
        ]);

        $allowedSenders = $this->allowedSenders($account);
        $requireDkim = filter_var($account->credential('require_dkim') ?? '1', FILTER_VALIDATE_BOOLEAN);
        $body = trim((string) ($data['body_text'] ?? '')) !== ''
            ? (string) $data['body_text']
            : (string) ($data['body_html'] ?? '');

        try {
            $parsed = $this->parser->parse(
                from: $data['from'],
                subject: (string) ($data['subject'] ?? ''),
                body: $body,
                authenticationResults: $data['authentication_results'] ?? null,
                receivedAt: $data['received_at'] ?? null,
                allowedSenders: $allowedSenders,
                requireDkim: $requireDkim,
            );
        } catch (InvalidArgumentException $e) {
            $reason = $e->getMessage();
            $authFailure = str_contains($reason, 'sender') || str_contains($reason, 'DKIM');
            if ($authFailure) {
                Log::warning('FamPay email rejected by authentication policy', [
                    'payment_account_id' => $account->id,
                    'reason' => $reason,
                ]);

                return response()->json(['accepted' => false, 'message' => $reason], 422);
            }

            return response()->json(['accepted' => false, 'ignored' => true, 'message' => $reason], 202);
        }

        try {
            $receipt = DB::transaction(function () use ($account, $data, $parsed) {
                $existing = FamPayEmailReceipt::query()
                    ->where('payment_account_id', $account->id)
                    ->where(function ($q) use ($data, $parsed) {
                        $q->where('message_id', $data['message_id'])
                            ->orWhere('utr', $parsed['utr']);
                    })
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }

                return FamPayEmailReceipt::create([
                    'payment_account_id' => $account->id,
                    'user_id' => $account->user_id,
                    'message_id' => $data['message_id'],
                    'utr' => $parsed['utr'],
                    'provider_txn_id' => $parsed['provider_txn_id'],
                    'amount' => $parsed['amount'],
                    'currency' => 'INR',
                    'sender_email' => $parsed['sender_email'],
                    'order_note' => $parsed['order_note'],
                    'dkim_verified' => $parsed['dkim_verified'],
                    'spf_verified' => $parsed['spf_verified'],
                    'occurred_at' => $parsed['occurred_at'],
                    'received_at' => $parsed['received_at'],
                    'raw_metadata' => [
                        'subject' => mb_substr((string) ($data['subject'] ?? ''), 0, 200),
                        'dkim_verified' => $parsed['dkim_verified'],
                        'spf_verified' => $parsed['spf_verified'],
                    ],
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['accepted' => true, 'duplicate' => true]);
        }

        $matchedOrderNo = $this->attemptImmediateVerification($account, $receipt);

        return response()->json([
            'accepted' => true,
            'receipt_id' => $receipt->id,
            'matched_order_no' => $matchedOrderNo,
        ], 201);
    }

    /**
     * @return string[]
     */
    private function allowedSenders(PaymentAccount $account): array
    {
        $configured = (string) ($account->credential('allowed_senders') ?? '');
        if (trim($configured) === '') {
            return (array) config('gateway.fampay_email.default_allowed_senders', ['fampay.in', 'famapp.in']);
        }

        return array_values(array_filter(array_map('trim', explode(',', $configured))));
    }

    private function attemptImmediateVerification(PaymentAccount $account, FamPayEmailReceipt $receipt): ?string
    {
        if ($receipt->matched_order_id !== null) {
            return $receipt->matchedOrder?->order_no;
        }

        $graceHours = max(0, (int) config('gateway.late_payment_grace_hours', 24));
        $candidates = Order::query()
            ->where('payment_account_id', $account->id)
            ->where('environment', Order::LIVE)
            ->where('amount', $receipt->amount)
            ->where(function ($query) use ($graceHours) {
                $query->where('status', Order::PENDING)
                    ->when($graceHours > 0, fn ($q) => $q->orWhere(function ($expired) use ($graceHours) {
                        $expired->where('status', Order::EXPIRED)
                            ->where('expires_at', '<=', now())
                            ->where('expires_at', '>=', now()->subHours($graceHours));
                    }));
            })
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        // Check an order explicitly named in the UPI note first.
        if ($receipt->order_note !== null) {
            $prioritized = $candidates->first(fn (Order $order) => str_contains(strtoupper($receipt->order_note), strtoupper($order->order_no)));
            if ($prioritized) {
                $candidates = collect([$prioritized])->merge($candidates->reject(fn (Order $order) => $order->id === $prioritized->id));
            }
        }

        foreach ($candidates as $candidate) {
            try {
                $updated = $this->orders->check($candidate, force: true);
                if ($updated->status === Order::PAID) {
                    return $updated->order_no;
                }
            } catch (ValidationException) {
                continue;
            }
        }

        return null;
    }
}
