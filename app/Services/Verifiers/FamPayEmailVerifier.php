<?php

namespace App\Services\Verifiers;

use App\Models\FamPayEmailReceipt;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * Verifies FamPay payments using DKIM-verified email credit alerts ingested
 * into the local `fampay_email_receipts` table.
 */
class FamPayEmailVerifier implements Verifier
{
    public function check(Order $order): VerificationResult
    {
        $order->load('paymentAccount');
        $order->paymentAccount?->assertLiveProviderOrder($order, 'fampay_email');
        abort_unless($order->paymentAccount, 422, 'A matching payment account is required.');

        if (! (bool) config('gateway.enable_fampay_email', true)) {
            Log::info('FamPay email verification skipped: provider disabled by policy', [
                'order_id' => $order->order_no,
            ]);

            return VerificationResult::pending([
                'error' => 'FamPay email verification is disabled by platform policy',
                'code' => 'disabled',
            ]);
        }

        $account = $order->paymentAccount;
        $expectedAmount = number_format((float) $order->amount, 2, '.', '');
        $skewSeconds = max(0, (int) config('gateway.evidence_clock_skew_seconds', 300));
        $maxAgeSeconds = max(60, (int) config('gateway.evidence_max_age_seconds', 86400));
        $graceHours = max(0, (int) config('gateway.late_payment_grace_hours', 24));

        $windowStart = ($order->created_at ? $order->created_at->copy()->subSeconds($skewSeconds) : now()->subSeconds($skewSeconds))->utc();
        $minAllowedAge = now('UTC')->subSeconds($maxAgeSeconds);
        if ($windowStart->lt($minAllowedAge)) {
            $windowStart = $minAllowedAge;
        }

        $deadline = $order->originalExpiryDeadline();
        $windowEnd = ($deadline ? $deadline->addHours($graceHours)->addSeconds($skewSeconds) : now()->addSeconds($skewSeconds))->utc();

        $candidates = FamPayEmailReceipt::query()
            ->where('payment_account_id', $account->id)
            ->whereNull('matched_order_id')
            ->where('currency', 'INR')
            ->where('amount', $expectedAmount)
            ->where('occurred_at', '>=', $windowStart->toDateTimeString())
            ->where('occurred_at', '<=', $windowEnd->toDateTimeString())
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            return VerificationResult::pending();
        }

        // Priority 1: Exact order_no match embedded in the UPI note (`tn`).
        $exactMatch = $candidates->first(function (FamPayEmailReceipt $receipt) use ($order) {
            return $receipt->order_note !== null
                && str_contains(strtoupper($receipt->order_note), strtoupper($order->order_no))
                && ! $this->isUtrTaken($order, $receipt->utr);
        });

        if ($exactMatch !== null) {
            return $this->toResult($order, $exactMatch);
        }

        // Priority 2: Unreferenced credit email (must not belong to another ORD/TST order
        // and must not collide with multiple open orders of the exact same amount).
        $unreferenced = $candidates->filter(function (FamPayEmailReceipt $receipt) use ($order) {
            if ($receipt->order_note !== null && preg_match('/\b(?:ORD|TST)[A-Za-z0-9]{16}\b/i', $receipt->order_note)) {
                return false;
            }

            return ! $this->isUtrTaken($order, $receipt->utr);
        });

        if ($unreferenced->isEmpty()) {
            return VerificationResult::pending();
        }

        $candidate = $unreferenced->first();
        $strictMode = $account->credential('match_mode') === 'strict';
        if ($this->hasCompetingOpenOrder($order, $candidate->occurred_at, $expectedAmount, $graceHours, $strictMode)) {
            Log::info('FamPay email match deferred due to multiple open orders with identical amount', [
                'order_id' => $order->order_no,
                'payment_account_id' => $account->id,
                'amount' => $expectedAmount,
            ]);

            return VerificationResult::pending([
                'error' => 'Multiple open orders share this exact amount without an order reference note.',
                'code' => 'ambiguous_amount_match',
            ]);
        }

        return $this->toResult($order, $candidate);
    }

    private function hasCompetingOpenOrder(
        Order $order,
        \Carbon\CarbonImmutable $occurredAt,
        string $expectedAmount,
        int $graceHours,
        bool $strictMode = false,
    ): bool {
        $zone = config('app.timezone', 'UTC');
        $occurredLocal = $occurredAt->setTimezone($zone);
        $latestCreation = $occurredLocal->addSeconds(15);
        $orderDeadline = $order->originalExpiryDeadline()?->setTimezone($zone);

        $wasActiveAtPayment = $order->created_at !== null
            && $order->created_at->lte($latestCreation)
            && $orderDeadline !== null
            && $orderDeadline->gte($occurredLocal->subSeconds(15));

        if ($wasActiveAtPayment) {
            // In default mode, when multiple open orders share an unreferenced amount,
            // match the newest active order at $occurredAt so abandoned retries don't block new links.
            return Order::query()
                ->where('payment_account_id', $order->payment_account_id)
                ->where('environment', Order::LIVE)
                ->whereKeyNot($order->id)
                ->when(! $strictMode, fn ($q) => $q->where('id', '>', $order->id))
                ->where('amount', $expectedAmount)
                ->whereIn('status', [Order::PENDING, Order::EXPIRED])
                ->where('created_at', '<=', $latestCreation)
                ->where(function ($query) use ($occurredLocal) {
                    $minEnd = $occurredLocal->subSeconds(15);
                    $query->where('original_expires_at', '>=', $minEnd)
                        ->orWhere(fn ($fallback) => $fallback->whereNull('original_expires_at')->where('expires_at', '>=', $minEnd));
                })
                ->exists();
        }

        // Late-payment fallback (paid after order expiry): check any open or recoverable order
        // created before the payment whose recovery window covers $occurredAt.
        $earliestOriginalExpiry = $occurredLocal->subHours($graceHours)->subSeconds(15);

        return Order::query()
            ->where('payment_account_id', $order->payment_account_id)
            ->where('environment', Order::LIVE)
            ->whereKeyNot($order->id)
            ->when(! $strictMode, fn ($q) => $q->where('id', '>', $order->id))
            ->where('amount', $expectedAmount)
            ->where('created_at', '<=', $latestCreation)
            ->where(function ($query) use ($earliestOriginalExpiry) {
                $query->where('original_expires_at', '>=', $earliestOriginalExpiry)
                    ->orWhere(fn ($fallback) => $fallback->whereNull('original_expires_at')->where('expires_at', '>=', $earliestOriginalExpiry));
            })
            ->where(function ($query) use ($graceHours) {
                $query->where('status', Order::PENDING)
                    ->when($graceHours > 0, fn ($q) => $q->orWhere(function ($expired) use ($graceHours) {
                        $expired->where('status', Order::EXPIRED)
                            ->where('expires_at', '<=', now())
                            ->where('expires_at', '>=', now()->subHours($graceHours));
                    }));
            })
            ->exists();
    }

    private function isUtrTaken(Order $order, ?string $utr): bool
    {
        if ($utr === null || trim($utr) === '') {
            return false;
        }

        return Order::query()
            ->where('user_id', $order->user_id)
            ->whereKeyNot($order->id)
            ->where('utr', $utr)
            ->exists();
    }

    private function toResult(Order $order, FamPayEmailReceipt $receipt): VerificationResult
    {
        return VerificationResult::fromFamPayEmail(
            order: $order,
            amount: $receipt->amount,
            utr: $receipt->utr,
            txnId: $receipt->provider_txn_id,
            raw: [
                'fampay_receipt_id' => $receipt->id,
                'message_id' => $receipt->message_id,
                'sender_email' => $receipt->sender_email,
                'dkim_verified' => $receipt->dkim_verified,
                'spf_verified' => $receipt->spf_verified,
                'order_note' => $receipt->order_note,
            ],
            occurredAt: $receipt->occurred_at,
        );
    }
}
