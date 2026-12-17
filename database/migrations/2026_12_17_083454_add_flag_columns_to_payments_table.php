<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A "flagged" payment: the provider says it was paid, but we did not accept it automatically
     * (paid after the cancel, another currency, no amount, a different amount...). The payment
     * stays unpaid until a staff member decides. These columns hold the flag and that decision.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // paid_after_cancel, wrong_currency, no_amount, amount_mismatch or not_accepted
            $table->string('flag_reason', 30)->nullable()->after('note');
            $table->timestamp('flagged_at')->nullable()->after('flag_reason');
            // What the provider said was paid (may differ from what we asked for)
            $table->decimal('received_amount', 12, 2)->nullable()->after('flagged_at');
            $table->string('received_currency', 3)->nullable()->after('received_amount');
            $table->string('received_reference', 100)->nullable()->after('received_currency');
            // The staff decision: reviewed (nothing else to do), refunded or confirmed (paid by hand)
            $table->timestamp('reviewed_at')->nullable()->after('received_reference');
            $table->foreignId('reviewed_by')->nullable()->after('reviewed_at')->constrained('users')->nullOnDelete();
            $table->string('review_action', 20)->nullable()->after('reviewed_by');
            $table->string('review_note', 500)->nullable()->after('review_action');

            // "Open flags" = flagged and not reviewed yet: the admin list asks for them often
            $table->index(['flagged_at', 'reviewed_at']);
        });

        $this->backfillFromRefusedEvents();
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['flagged_at', 'reviewed_at']);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn([
                'flag_reason', 'flagged_at', 'received_amount', 'received_currency',
                'received_reference', 'reviewed_at', 'review_action', 'review_note',
            ]);
        });
    }

    /**
     * Payments refused before these columns existed only have a "refused" event.
     * They become open flags, with the reason read from the saved message.
     */
    private function backfillFromRefusedEvents(): void
    {
        $firstRefusals = DB::table('payment_events')
            ->where('type', 'refused')
            ->selectRaw('payment_id, MIN(id) as first_id')
            ->groupBy('payment_id')
            ->get();

        foreach ($firstRefusals as $row) {
            $event = DB::table('payment_events')->find($row->first_id);
            $message = (string) (json_decode((string) $event->data, true)['message'] ?? '');

            DB::table('payments')
                ->where('id', $row->payment_id)
                ->whereNull('flagged_at')
                ->update([
                    'flag_reason' => $this->reasonFrom($message),
                    'flagged_at' => $event->created_at,
                ]);
        }
    }

    // The old messages, written by PaymentVerificationService::verify()
    private function reasonFrom(string $message): string
    {
        return match (true) {
            str_contains($message, 'AFTER the order was cancelled'),
            str_contains($message, 'cancelled') => 'paid_after_cancel',
            str_contains($message, 'instead of') => 'wrong_currency',
            str_contains($message, 'without an amount') => 'no_amount',
            str_contains(strtolower($message), 'amount') => 'amount_mismatch',
            default => 'not_accepted',
        };
    }
};
