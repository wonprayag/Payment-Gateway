<?php

namespace App\Services\Verifiers;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Extracts and validates credit transaction evidence from FamPay notification emails.
 */
class FamPayEmailParser
{
    /**
     * @param  string[]  $allowedSenders
     * @return array{
     *     sender_email: string,
     *     dkim_verified: bool,
     *     spf_verified: bool,
     *     amount: string,
     *     utr: string,
     *     provider_txn_id: ?string,
     *     order_note: ?string,
     *     occurred_at: CarbonImmutable,
     *     received_at: CarbonImmutable,
     * }
     */
    public function parse(
        string $from,
        string $subject,
        string $body,
        ?string $authenticationResults = null,
        ?string $receivedAt = null,
        array $allowedSenders = [],
        bool $requireDkim = true,
    ): array {
        $senderEmail = $this->extractSenderEmail($from);
        if ($senderEmail === '' || ! $this->isAllowedSender($senderEmail, $allowedSenders)) {
            throw new InvalidArgumentException('Email sender is not in the allowed FamPay sender list.');
        }

        $dkimVerified = $this->hasAuthPass($authenticationResults, 'dkim');
        $spfVerified = $this->hasAuthPass($authenticationResults, 'spf');
        if ($requireDkim && ! $dkimVerified) {
            throw new InvalidArgumentException('DKIM authentication did not pass for this email.');
        }

        $subject = $this->decodeMimeHeader($subject);
        $decodedBody = $this->extractReadableBody($body);
        $text = $this->normalizeText($subject."\n".$decodedBody);
        if (! $this->isCreditNotification($text)) {
            throw new InvalidArgumentException('Email is not a confirmed incoming UPI credit notification.');
        }

        $amount = $this->extractAmount($text);
        if ($amount === null) {
            throw new InvalidArgumentException('Could not extract a valid INR amount from the email.');
        }

        [$utr, $providerTxnId] = $this->extractReferences($text);
        if ($utr === null && $providerTxnId === null) {
            throw new InvalidArgumentException('Could not extract a UTR or transaction reference from the email.');
        }

        $received = $this->parseTimestamp($receivedAt) ?? CarbonImmutable::now('UTC');
        $occurred = $this->extractTransactionTimestamp($text) ?? $received;

        return [
            'sender_email' => $senderEmail,
            'dkim_verified' => $dkimVerified,
            'spf_verified' => $spfVerified,
            'amount' => $amount,
            'utr' => $utr ?? $providerTxnId,
            'provider_txn_id' => $providerTxnId ?? $utr,
            'order_note' => $this->extractOrderNote($text),
            'occurred_at' => $occurred,
            'received_at' => $received,
        ];
    }

    private function extractSenderEmail(string $from): string
    {
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $from, $matches)) {
            $candidate = strtolower(trim($matches[1]));
        } else {
            $candidate = strtolower(trim($from));
        }

        return filter_var($candidate, FILTER_VALIDATE_EMAIL) ? $candidate : '';
    }

    /**
     * @param  string[]  $allowedSenders
     */
    private function isAllowedSender(string $senderEmail, array $allowedSenders): bool
    {
        $patterns = array_values(array_filter(array_map(
            fn (string $entry) => strtolower(trim($entry)),
            $allowedSenders ?: config('gateway.fampay_email.default_allowed_senders', ['fampay.in', 'famapp.in'])
        )));

        if ($patterns === []) {
            return false;
        }

        [, $senderDomain] = explode('@', $senderEmail, 2);

        foreach ($patterns as $pattern) {
            $pattern = ltrim($pattern, '@');
            if ($pattern === '') {
                continue;
            }
            if (str_contains($pattern, '@')) {
                if ($senderEmail === $pattern) {
                    return true;
                }

                continue;
            }
            if ($senderDomain === $pattern || str_ends_with($senderDomain, '.'.$pattern)) {
                return true;
            }
        }

        return false;
    }

    private function hasAuthPass(?string $header, string $mechanism): bool
    {
        if ($header === null || trim($header) === '') {
            return false;
        }

        return (bool) preg_match('/\b'.preg_quote($mechanism, '/').'\s*=\s*pass\b/i', $header);
    }

    private function decodeMimeHeader(string $value): string
    {
        if (str_contains($value, '=?') && function_exists('mb_decode_mimeheader')) {
            return (string) @mb_decode_mimeheader($value);
        }

        return $value;
    }

    private function extractReadableBody(string $raw): string
    {
        // Decode raw multipart MIME or quoted-printable/base64 payloads (e.g. from Cloudflare Email Workers).
        if (preg_match('/Content-Transfer-Encoding:\s*quoted-printable\b/i', $raw)) {
            if (preg_match('/Content-Type:\s*text\/plain\b.*?\r?\n\r?\n(.*?)(?:\r?\n--[A-Za-z0-9\'()+_,\-.\/:=? ]+|$)/is', $raw, $m)) {
                return quoted_printable_decode($m[1]);
            }

            return quoted_printable_decode($raw);
        }

        if (preg_match('/Content-Transfer-Encoding:\s*base64\b/i', $raw)
            && preg_match('/Content-Type:\s*text\/plain\b.*?\r?\n\r?\n([A-Za-z0-9+\/=\r\n]+)(?:\r?\n--|$)/is', $raw, $m)) {
            $decoded = base64_decode(preg_replace('/\s+/', '', $m[1]), true);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        if (preg_match('/=E2=82=B9|=\r?\n/', $raw) && ! str_contains($raw, '<html')) {
            return quoted_printable_decode($raw);
        }

        return $raw;
    }

    private function normalizeText(string $raw): string
    {
        $withoutScripts = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $raw) ?? $raw;
        $decoded = html_entity_decode(strip_tags($withoutScripts), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[ \t]+/', ' ', str_replace(["\r\n", "\r"], "\n", $decoded)));
    }

    private function isCreditNotification(string $text): bool
    {
        if (preg_match('/\b(?:otp|one[\s\-]time\s+password|verification\s+code|payment\s+failed|transaction\s+failed|payment\s+declined|debited\s+from|you\s+paid|withdrawn)\b/i', $text)) {
            return false;
        }

        if (preg_match('/\b(?:paid|sent|transferred)\s+(?:₹|rs\.?|inr)\s*[0-9]/i', $text)) {
            return false;
        }

        return (bool) preg_match('/\b(?:received|credited|paid\s+you|sent\s+you|added\s+to\s+your)\b/i', $text);
    }

    private function extractAmount(string $text): ?string
    {
        if (! preg_match('/(?:₹|Rs\.?|INR)\s*([0-9]{1,3}(?:,[0-9]{2,3})*(?:\.[0-9]{1,2})?|[0-9]+(?:\.[0-9]{1,2})?)/i', $text, $matches)) {
            return null;
        }

        $numeric = str_replace(',', '', $matches[1]);
        if (! is_numeric($numeric) || (float) $numeric <= 0) {
            return null;
        }

        return number_format((float) $numeric, 2, '.', '');
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function extractReferences(string $text): array
    {
        $utr = null;
        $txnId = null;

        if (preg_match('/(?:utr|rrn|upi\s*ref(?:erence)?(?:\s*no\.?)?|ref(?:erence)?\s*(?:id|no\.?|number))\s*[:#\-]?\s*(\d{12})\b/i', $text, $matches)) {
            $utr = $matches[1];
        } elseif (preg_match('/\b(\d{12})\b/', $text, $matches)) {
            $utr = $matches[1];
        }

        if (preg_match('/(?:transaction\s*id|txn\s*id|fam\s*ref(?:erence)?)\s*[:#\-]?\s*([A-Za-z0-9]{8,40})\b/i', $text, $matches)) {
            $txnId = strtoupper($matches[1]);
        }

        return [$utr, $txnId];
    }

    private function extractOrderNote(string $text): ?string
    {
        if (preg_match('/\b((?:ORD|TST)[A-Za-z0-9]{16})\b/i', $text, $matches)) {
            return strtoupper($matches[1]);
        }

        if (preg_match('/(?:note|remark|message|description)\s*[:\-]\s*([^\r\n]{1,120})/i', $text, $matches)) {
            $note = trim($matches[1]);

            return $note !== '' ? mb_substr($note, 0, 191) : null;
        }

        return null;
    }

    private function extractTransactionTimestamp(string $text): ?CarbonImmutable
    {
        $tz = config('gateway.provider_timezone', 'Asia/Kolkata');

        // FamApp format: "06:14 PM IST, 11 December 2026"
        if (preg_match('/\b(\d{1,2}:\d{2}(?::\d{2})?\s*(?:AM|PM)?)\s*(?:IST)?[,\s]+(\d{1,2}\s+[A-Za-z]{3,9}\s+\d{4})\b/i', $text, $matches)) {
            $parsed = $this->parseTimestamp($matches[2].' '.$matches[1], $tz);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        $patterns = [
            '/\b(\d{1,2}\s+[A-Za-z]{3,9}\s+\d{4}[,\s]+\d{1,2}:\d{2}(?::\d{2})?\s*(?:AM|PM)?)\b/i',
            '/\b(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?(?:\s*(?:AM|PM))?)\b/i',
            '/\b(\d{2}[\/\-]\d{2}[\/\-]\d{4}[,\s]+\d{1,2}:\d{2}(?::\d{2})?\s*(?:AM|PM)?)\b/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                $parsed = $this->parseTimestamp($matches[1], $tz);
                if ($parsed !== null) {
                    return $parsed;
                }
            }
        }

        return null;
    }

    private function parseTimestamp(?string $value, ?string $timezone = null): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);
        $tz = $timezone ?: 'UTC';

        try {
            if (preg_match('/(?:Z|[+-]\d{2}:?\d{2}|GMT|UTC)$/i', $trimmed)) {
                return CarbonImmutable::parse($trimmed)->utc();
            }

            return CarbonImmutable::parse($trimmed, $tz)->utc();
        } catch (\Throwable) {
            return null;
        }
    }
}
