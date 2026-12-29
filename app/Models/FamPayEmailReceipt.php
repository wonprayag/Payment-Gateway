<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FamPayEmailReceipt extends Model
{
    protected $table = 'fampay_email_receipts';

    protected $fillable = [
        'payment_account_id',
        'user_id',
        'matched_order_id',
        'message_id',
        'utr',
        'provider_txn_id',
        'amount',
        'currency',
        'sender_email',
        'order_note',
        'dkim_verified',
        'spf_verified',
        'occurred_at',
        'received_at',
        'matched_at',
        'raw_metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'dkim_verified' => 'boolean',
            'spf_verified' => 'boolean',
            'occurred_at' => UtcDateTime::class,
            'received_at' => UtcDateTime::class,
            'matched_at' => UtcDateTime::class,
            'raw_metadata' => 'array',
        ];
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function matchedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'matched_order_id');
    }
}
