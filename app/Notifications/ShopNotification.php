<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

// The base of every in-app notification in the shop.
//
// We do NOT store finished English text. We store a translation KEY and its PARAMS, e.g.
//   key: "order.status_changed", params: {order_id: 12, order_number: "SS-...", status: "shipped"}
// The Angular app turns that into text in the reader's language (English or Khmer),
// so an old notification also follows a language switch made later.
abstract class ShopNotification extends Notification
{
    // The translation key, e.g. "order.placed". Also saved in the "type" column.
    abstract public function key(): string;

    // The facts the message needs (ids, order number, status, points...). No finished text.
    abstract public function params(): array;

    // In-app only for now (saved in the "notifications" table). Email can be added here later.
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    // Laravel saves this array as JSON in the "data" column
    public function toDatabase(object $notifiable): array
    {
        return [
            'key' => $this->key(),
            'params' => $this->params(),
        ];
    }

    // The "type" column: our short key instead of the long class name
    public function databaseType(object $notifiable): string
    {
        return $this->key();
    }
}
