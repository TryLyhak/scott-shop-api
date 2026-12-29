<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * The "we received your order" email. Only sent by email: the in-app message is OrderPlaced.
 *
 * The texts are in lang/{en,km}/shop.php (order_mail.*). Laravel writes the email in the
 * user's saved language, because User::preferredLocale() returns it.
 */
class OrderConfirmation extends Notification
{
    public function __construct(public Order $order) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->order;

        $mail = (new MailMessage)
            ->subject(__('shop.order_mail.subject', ['number' => $order->order_number]))
            ->greeting(__('shop.order_mail.greeting'))
            ->line(__('shop.order_mail.intro', ['number' => $order->order_number]));

        // The names and prices are the copies kept in the order, so they are what was really bought
        $order->loadMissing('items')->items->each(fn (OrderItem $item) => $mail->line(
            $this->plainText($item->quantity.' × '.$item->product_name.$this->options($item).': '.$this->money($item->line_total))
        ));

        return $mail
            ->line(__('shop.order_mail.total', ['total' => $this->money($order->total)]))
            ->line(__($order->payment_method === 'cod' ? 'shop.order_mail.pay_cash' : 'shop.order_mail.pay_online'))
            ->action(__('shop.order_mail.action'), config('shop.frontend_url').'/orders/'.$order->id)
            ->salutation(__('shop.order_mail.salutation'));
    }

    // The options that were bought, e.g. " (XL, Blue)". Nothing for a product without options.
    private function options(OrderItem $item): string
    {
        $values = array_map(
            // The Khmer name when the email is in Khmer and there is one, otherwise the English name
            fn (array $option) => app()->getLocale() === 'km' && filled($option['value_km'] ?? null) ? $option['value_km'] : $option['value'],
            $item->variant_options ?? [],
        );

        return $values ? ' ('.implode(', ', $values).')' : '';
    }

    /**
     * Laravel reads email lines as Markdown, so a name like "*Soft* [Tee](...)" would become
     * formatting or a link. Every special character is sent as its number code ("*" = "&#42;"):
     * mail programs show the normal character, and it can never become Markdown or HTML.
     */
    private function plainText(string $text): HtmlString
    {
        $oneLine = preg_replace('/\s+/u', ' ', $text);

        return new HtmlString(preg_replace_callback('/[[:punct:]]/', fn (array $found) => '&#'.ord($found[0]).';', $oneLine));
    }

    private function money(string|float $amount): string
    {
        return '$'.number_format((float) $amount, 2);
    }
}
