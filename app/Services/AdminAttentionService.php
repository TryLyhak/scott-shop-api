<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Review;
use App\Models\User;

/**
 * How much work is waiting for the staff: the numbers of the badges in the admin menu.
 *
 * The numbers are counted from the records themselves, never from "read" marks. So everybody with the
 * same permissions sees the same number, and it only goes down when somebody really handles the record.
 */
class AdminAttentionService
{
    // The permissions that give at least one count (see countsFor)
    private const PERMISSIONS = ['orders.update_status', 'payments.verify', 'payments.refund', 'reviews.moderate'];

    // May this person see at least one count? (Who may listen to the live signal: routes/channels.php)
    public function hasAnyCount(User $user): bool
    {
        return array_intersect(self::PERMISSIONS, $this->permissionsOf($user)) !== [];
    }

    /**
     * Only the counts this person can act on. A count they may not see is left out (it is not 0).
     *
     * @return array{orders?: int, payments?: int, reviews?: int}
     */
    public function countsFor(User $user): array
    {
        $permissions = $this->permissionsOf($user);
        $counts = [];

        if (in_array('orders.update_status', $permissions, true)) {
            $counts['orders'] = Order::needsAttention()->count();
        }

        // Two kinds of payment work, each with its own permission
        $canCheckFlags = in_array('payments.verify', $permissions, true);
        $canRefund = in_array('payments.refund', $permissions, true);
        if ($canCheckFlags || $canRefund) {
            $counts['payments'] = $this->payments($canCheckFlags, $canRefund);
        }

        if (in_array('reviews.moderate', $permissions, true)) {
            $counts['reviews'] = Review::pending()->count();
        }

        return $counts;
    }

    // Flagged payments nobody decided on yet + refunds that must still be sent in the PayWay portal
    private function payments(bool $canCheckFlags, bool $canRefund): int
    {
        $flags = $canCheckFlags ? Payment::withOpenFlag()->count() : 0;

        if (! $canRefund) {
            return $flags;
        }

        $refunds = Refund::where('status', 'awaiting_manual');
        if ($canCheckFlags) {
            // A payment that is already counted as flagged is not counted a second time
            $refunds->whereDoesntHave('payment', fn ($payment) => $payment->withOpenFlag());
        }

        return $flags + $refunds->count();
    }

    /**
     * The names of all this person's permissions, loaded once (not one query for each check).
     *
     * @return list<string>
     */
    private function permissionsOf(User $user): array
    {
        return $user->roles()->with('permissions:id,name')->get()
            ->pluck('permissions')->flatten()->pluck('name')->unique()->values()->all();
    }
}
