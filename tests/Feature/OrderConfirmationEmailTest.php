<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use App\Models\User;
use App\Notifications\OrderConfirmation;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

// The email a customer gets after placing an order (in their language, once per order)
class OrderConfirmationEmailTest extends TestCase
{
    /** @return array<int, Email> */
    private function sentEmails(): array
    {
        return collect(app('mailer')->getSymfonyTransport()->messages())
            ->map(fn ($sent) => $sent->getOriginalMessage())
            ->all();
    }

    private function checkoutData(User $customer, string $key): array
    {
        return $this->withExpectedTotal($customer, ['address_id' => $customer->addresses()->first()->id, 'payment_method' => 'cod', 'idempotency_key' => $key]);
    }

    public function test_the_customer_gets_an_email_with_the_order(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct(['name' => 'Linen Shirt', 'price' => 24]), 2);

        $emails = $this->sentEmails();
        $this->assertCount(1, $emails);
        $this->assertSame($customer->email, $emails[0]->getTo()[0]->getAddress());
        $this->assertStringContainsString($order->order_number, $emails[0]->getSubject());

        $body = $emails[0]->getHtmlBody();
        $this->assertStringContainsString('2 × Linen Shirt: $48.00', $body);
        $this->assertStringContainsString('$'.number_format((float) $order->total, 2), $body);
        $this->assertStringContainsString(config('shop.frontend_url').'/orders/'.$order->id, $body);
    }

    public function test_the_email_is_in_the_customers_language(): void
    {
        $customer = $this->makeCustomer(['language' => 'km']);
        $order = $this->placeOrder($customer, $this->makeProduct());

        $this->assertSame(
            __('shop.order_mail.subject', ['number' => $order->order_number], 'km'),
            $this->sentEmails()[0]->getSubject(),
        );
    }

    public function test_a_repeated_checkout_request_sends_no_second_email(): void
    {
        Notification::fake();
        $customer = $this->makeCustomer();
        $this->makeAddress($customer);
        $this->putInCart($customer, $this->makeProduct());
        Sanctum::actingAs($customer);

        $data = $this->checkoutData($customer, 'same-key-for-both-requests');
        $this->postJson('/api/v1/checkout', $data)->assertCreated();
        $this->postJson('/api/v1/checkout', $data)->assertOk();

        Notification::assertSentToTimes($customer, OrderConfirmation::class, 1);
    }

    public function test_a_broken_mail_server_does_not_break_the_order(): void
    {
        // Only the email fails; the in-app notifications still work
        app('mailer')->setSymfonyTransport(new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new RuntimeException('The mail server is down.');
            }

            public function __toString(): string
            {
                return 'broken';
            }
        });

        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct());

        $this->assertSame('pending', $order->status);
    }

    // ---- The options that were bought (QA review M1) ----

    /**
     * A product with one option, e.g. ['Size' => ['XL', 'ធំ'], 'Color' => ['Blue', null]] (English, Khmer)
     *
     * @param  array<string, array{string, ?string}>  $options
     */
    private function makeOption(Product $product, array $options): ProductVariant
    {
        $variant = $product->variants()->create(['sku' => 'SKU-'.Str::random(6), 'stock_quantity' => 10, 'is_active' => true]);

        foreach ($options as $attribute => [$value, $khmer]) {
            $variant->values()->attach(
                ProductAttribute::firstOrCreate(['slug' => Str::slug($attribute)], ['name' => $attribute])
                    ->values()->firstOrCreate(['value' => $value], ['value_km' => $khmer])
            );
        }

        return $variant;
    }

    // Buys several lines in one order: [[product, option or null, quantity], ...]
    private function buy(User $customer, array $lines): Order
    {
        $cart = $customer->cart()->firstOrCreate();
        foreach ($lines as [$product, $variant, $quantity]) {
            $cart->items()->create(['product_id' => $product->id, 'variant_id' => $variant?->id, 'quantity' => $quantity]);
        }
        $this->makeAddress($customer);
        Sanctum::actingAs($customer);

        $id = $this->postJson('/api/v1/checkout', $this->checkoutData($customer, Str::random(24)))->assertCreated()->json('data.id');

        return Order::findOrFail($id);
    }

    // The plain text a person reads in the HTML version (no tags, "&lt;" shown as "<")
    private function readHtml(Email $email): string
    {
        return html_entity_decode(strip_tags($email->getHtmlBody()), ENT_QUOTES);
    }

    public function test_it_says_which_options_were_bought(): void
    {
        $shirt = $this->makeProduct(['name' => 'Linen Shirt', 'price' => 20, 'has_variants' => true]);
        $blue = $this->makeOption($shirt, ['Size' => ['XL', null], 'Color' => ['Blue', null]]);
        $red = $this->makeOption($shirt, ['Size' => ['M', null], 'Color' => ['Red', null]]);
        $mug = $this->makeProduct(['name' => 'Mug', 'price' => 5]);

        $this->buy($this->makeCustomer(), [[$shirt, $blue, 2], [$shirt, $red, 1], [$mug, null, 3]]);

        // Mail programs show the HTML version or the plain text version: both must say it
        $email = $this->sentEmails()[0];
        foreach ([$this->readHtml($email), $email->getTextBody()] as $body) {
            $this->assertStringContainsString('2 × Linen Shirt (XL, Blue): $40.00', $body);
            $this->assertStringContainsString('1 × Linen Shirt (M, Red): $20.00', $body);
            $this->assertStringContainsString('3 × Mug: $15.00', $body); // no options: no empty "()"
        }
    }

    public function test_the_options_are_in_khmer_when_they_have_a_khmer_name(): void
    {
        $shirt = $this->makeProduct(['name' => 'Linen Shirt', 'price' => 20, 'has_variants' => true]);
        $option = $this->makeOption($shirt, ['Size' => ['XL', null], 'Color' => ['Blue', 'ខៀវ']]);

        $this->buy($this->makeCustomer(['language' => 'km']), [[$shirt, $option, 1]]);

        // "XL" has no Khmer name, so the English one is used
        $this->assertStringContainsString('Linen Shirt (XL, ខៀវ): $20.00', $this->readHtml($this->sentEmails()[0]));
    }

    // ---- How to pay ----

    public function test_it_says_how_to_pay(): void
    {
        $customer = $this->makeCustomer();
        $this->placeOrder($customer, $this->makeProduct());
        $this->placeOrder($customer, $this->makeProduct(), 1, ['payment_method' => 'khqr']);

        [$cash, $online] = array_map($this->readHtml(...), $this->sentEmails());

        $this->assertStringContainsString(__('shop.order_mail.pay_cash'), $cash);
        $this->assertStringNotContainsString(__('shop.order_mail.pay_online'), $cash);
        $this->assertStringContainsString(__('shop.order_mail.pay_online'), $online);
        $this->assertStringNotContainsString(__('shop.order_mail.pay_cash'), $online);
    }

    // ---- Names with special characters are plain text (QA review L7) ----

    #[DataProvider('unusualNames')]
    public function test_a_product_name_is_shown_exactly_as_it_is(string $name): void
    {
        $shirt = $this->makeProduct(['name' => $name, 'price' => 20, 'has_variants' => true]);
        $option = $this->makeOption($shirt, ['Size' => [$name, null]]); // option names follow the same rule

        $this->buy($this->makeCustomer(), [[$shirt, $option, 1]]);

        $email = $this->sentEmails()[0];
        $line = "1 × {$name} ({$name}): $20.00";
        $this->assertStringContainsString($line, $this->readHtml($email));
        $this->assertStringContainsString($line, $email->getTextBody());

        // No formatting, links, pictures or HTML of its own
        $html = $email->getHtmlBody();
        $this->assertDoesNotMatchRegularExpression('/<(em|strong|b|code|script|h2|li)\b/i', $html);
        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringNotContainsString('src="https://evil.example', $html);

        // The email's own formatting still works
        $this->assertMatchesRegularExpression('/<h1[^>]*>'.preg_quote(__('shop.order_mail.greeting'), '/').'/', $html);
        $this->assertStringContainsString('href="'.config('shop.frontend_url').'/orders/', $html);
    }

    /** @return array<string, array{string}> */
    public static function unusualNames(): array
    {
        return [
            'stars and underscores' => ['*Soft* **Tee** _new_ snake_case'],
            'a link' => ['Tee [win](https://evil.example) (2nd)'],
            'a picture' => ['![x](https://evil.example/a.png)'],
            'an automatic link' => ['<https://evil.example>'],
            'html' => ['<b>Bold</b> <script>alert(1)</script>'],
            'an html code' => ['Salt &amp; Pepper &lt;b&gt; &#42;'],
            'code, quotes and a backslash' => ['`code` 5" x 7\' C:\\new \\*'],
            'a heading, a list and a table' => ['# Big - one | two ~~no~~ 1. first'],
            'khmer' => ['អាវយឺត *ថ្មី* 50%'],
        ];
    }

    // ---- A slow or broken mail server (QA review L8) ----

    public function test_the_mail_server_gets_ten_seconds(): void
    {
        $stream = app('mail.manager')->createSymfonyTransport(config('mail.mailers.smtp'))->getStream();

        $this->assertEquals(10, $stream->getTimeout());
    }

    public function test_a_mail_server_that_never_answers_does_not_undo_the_order(): void
    {
        // A real mail server address that accepts the connection and then stays silent
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($silent, false), ':'), 1);
        app('mailer')->setSymfonyTransport(app('mail.manager')->createSymfonyTransport(
            ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $port, 'timeout' => 1] + config('mail.mailers.smtp')
        ));
        Exceptions::fake();
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 5]);

        $start = microtime(true);
        $order = $this->placeOrder($customer, $product, 2);

        $this->assertLessThan(5, microtime(true) - $start); // it stopped waiting
        Exceptions::assertReported(fn (TransportException $e) => str_contains($e->getMessage(), 'timed out'));

        // The order is complete: saved, stock taken, cart empty, and the in-app message is there
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(3, $product->fresh()->stock_quantity);
        $this->assertSame(0, $customer->cart->items()->count());
        $this->assertSame(1, $customer->notifications()->count());
        fclose($silent);
    }
}
