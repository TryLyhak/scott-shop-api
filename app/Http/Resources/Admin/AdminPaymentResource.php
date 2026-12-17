<?php

namespace App\Http\Resources\Admin;

use App\Models\PaymentEvent;
use App\Services\PaymentFlagService;
use App\Services\RefundService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// A payment for the admin payments list and detail.
// Never the QR text, the payment link, or the raw conversation with the provider.
class AdminPaymentResource extends JsonResource
{
    /**
     * The only fields of a provider conversation that staff see. Everything else
     * (customer name, email, phone, return links, ...) stays in the database only.
     */
    private const SAFE_EVENT_KEYS = [
        'tran_id', 'amount', 'currency', 'payment_option', 'status', 'code', 'message',
        'payment_status', 'payment_status_code', 'payment_amount', 'payment_currency',
        'total_amount', 'original_amount', 'refund_amount', 'apv', 'transaction_date',
        'payment_type', 'bank_name',
    ];

    public function toArray(Request $request): array
    {
        $order = $this->order;

        return [
            'id' => $this->id,
            'method' => $this->method,
            'gateway' => $this->gateway,
            'status' => $this->status,
            'amount' => (float) $this->amount,
            'currency' => $this->currency,
            'is_sandbox' => $this->is_sandbox,
            'merchant_reference' => $this->merchant_reference,
            'provider_reference' => $this->provider_reference,
            'provider_status' => $this->provider_status,
            'paid_at' => $this->paid_at,
            'checked_at' => $this->checked_at,
            'confirmed_by' => $this->confirmedBy?->name,
            'note' => $this->note,
            'created_at' => $this->created_at,
            'order' => $order ? [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'payment_status' => $order->payment_status,
            ] : null,
            'customer' => $order?->user ? [
                'id' => $order->user->id,
                'name' => $order->user->name,
                'email' => $order->user->email,
            ] : null,
            // Paid at the provider but not accepted automatically: a staff member decides
            'flag' => $this->flagged_at ? [
                'reason' => $this->flag_reason,
                'open' => $this->reviewed_at === null,
                'flagged_at' => $this->flagged_at,
                'message' => $this->note,
                'received_amount' => $this->received_amount === null ? null : (float) $this->received_amount,
                'received_currency' => $this->received_currency,
                'reviewed_at' => $this->reviewed_at,
                'reviewed_by' => $this->reviewedBy?->name,
                'review_action' => $this->review_action,
                'review_note' => $this->review_note,
            ] : null,
            // What can be decided now (the screen also checks the user's permissions)
            'flag_actions' => PaymentFlagService::actionsFor($this->resource, $order),
            'refund_channel' => RefundService::channelFor($this->resource),
            'refund' => $this->refund ? (new AdminRefundResource($this->refund))->resolve() : null,
            // Only on the detail: the diary of the conversation with the provider (safe fields only)
            'events' => $this->whenLoaded('events', fn () => $this->events->map(fn (PaymentEvent $event) => [
                'id' => $event->id,
                'type' => $event->type,       // purchase, check, callback, close or refused
                'result' => $event->result,
                'http_status' => $event->http_status,
                'details' => $this->safeDetails($event->data ?? []),
                'created_at' => $event->created_at,
            ])->values()),
        ];
    }

    /**
     * Flattens the saved data into "request.amount: 15.00" pairs, keeping only the safe keys.
     *
     * @return list<array{key: string, value: string}>
     */
    private function safeDetails(array $data, string $prefix = ''): array
    {
        $details = [];

        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $details = [...$details, ...$this->safeDetails($value, $path)];
            } elseif (in_array(strtolower((string) $key), self::SAFE_EVENT_KEYS, true) && $value !== null && $value !== '') {
                $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                $details[] = ['key' => $path, 'value' => mb_substr($text, 0, 300)];
            }
        }

        return $details;
    }
}
