<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\ShopNotification;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;

class NotificationService
{
    // Sends a staff notification to every ACTIVE staff account whose roles give this permission.
    // e.g. toStaffWith('orders.view', new NewOrderForStaff($order))
    // super_admin holds every permission, so it always receives them. Customers never do.
    public function toStaffWith(string $permission, ShopNotification $notification): void
    {
        $staff = User::staff()
            ->where('is_active', true)
            ->whereHas('roles.permissions', fn ($query) => $query->where('name', $permission))
            ->get();

        // The "database" channel only inserts rows. Called inside a DB transaction,
        // the rows are saved together with the order (or rolled back with it).
        Notification::send($staff, $notification);
    }

    // The user's OWN notifications, newest first
    public function listFor(User $user, bool $unreadOnly, int $perPage): LengthAwarePaginator
    {
        $query = $unreadOnly ? $user->unreadNotifications() : $user->notifications();

        // notifications() is already sorted newest first by Laravel
        return $query->paginate($perPage)->withQueryString();
    }

    public function unreadCount(User $user): int
    {
        return $user->unreadNotifications()->count();
    }

    // Marks one notification as read. Only the user's own: anyone else's id gives a 404.
    public function markRead(User $user, string $id): DatabaseNotification
    {
        $notification = $user->notifications()->findOrFail($id);
        $notification->markAsRead(); // does nothing if it was already read

        return $notification;
    }

    // Marks all of the user's unread notifications as read. Returns how many changed.
    public function markAllRead(User $user): int
    {
        return $user->unreadNotifications()->update(['read_at' => now()]);
    }
}
