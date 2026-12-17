<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\RefundService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminPaymentTest extends TestCase
{
    // A KHQR order, paid through the signed sandbox confirmation (unless $pay is false)
    private function onlineOrder(?User $customer = null, float $price = 10, bool $pay = true): Order
    {
        $order = $this->placeOrder(
            $customer ?? $this->makeCustomer(),
            $this->makeProduct(['price' => $price]),
            1,
            ['payment_method' => 'khqr'],
        );
        if ($pay) {
            $this->sendConfirmation($this->confirmationPayload($order->payments()->firstOrFail()))->assertOk();
        }

        return $order->fresh();
    }

    private function asManager(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));
    }

    // The payment ids of a list answer, in order
    private function ids(string $query = ''): array
    {
        return collect($this->getJson('/api/v1/admin/payments'.$query)->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_the_list_shows_each_payment_with_its_order_and_customer(): void
    {
        $customer = $this->makeCustomer(['name' => 'Sokha Chan', 'email' => 'sokha@example.com']);
        $order = $this->onlineOrder($customer);
        $this->asManager();

        $this->getJson('/api/v1/admin/payments')
            ->assertOk()
            ->assertJsonPath('data.0.order.order_number', $order->order_number)
            ->assertJsonPath('data.0.customer.email', 'sokha@example.com')
            ->assertJsonPath('data.0.status', 'paid')
            ->assertJsonPath('data.0.method', 'khqr')
            ->assertJsonPath('data.0.gateway', 'simulated')
            ->assertJsonPath('data.0.refund', null)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.awaiting_refunds', 0)
            // The QR text and payment link are never part of the admin list
            ->assertJsonMissingPath('data.0.qr_payload')
            ->assertJsonMissingPath('data.0.deeplink')
            ->assertJsonMissingPath('data.0.events');

        $this->assertEquals($order->total, $this->getJson('/api/v1/admin/payments')->json('data.0.amount'));
    }

    public function test_it_filters_by_status_method_and_gateway(): void
    {
        $paid = $this->onlineOrder()->payments()->first();
        $unpaid = $this->onlineOrder(pay: false)->payments()->first();
        $cod = $this->placeOrder($this->makeCustomer(), $this->makeProduct())->payments()->first();
        $payway = $this->onlineOrder()->payments()->first();
        $payway->update(['gateway' => 'payway']);
        $this->asManager();

        $this->assertEqualsCanonicalizing([$paid->id, $payway->id], $this->ids('?status=paid'));
        $this->assertSame([$unpaid->id], $this->ids('?status=pending&method=khqr'));
        $this->assertSame([$cod->id], $this->ids('?method=cod'));
        $this->assertSame([$payway->id], $this->ids('?gateway=payway'));
    }

    public function test_it_finds_refunds_still_waiting_to_be_sent_in_payway(): void
    {
        $waiting = $this->onlineOrder();
        $waiting->payments()->update(['gateway' => 'payway']);
        $done = $this->onlineOrder();
        $untouched = $this->onlineOrder();

        $refunds = app(RefundService::class);
        $staff = $this->makeStaff('store_manager');
        $refunds->refund($staff, $waiting->payments()->value('id'), 'Waiting', null);
        $refunds->refund($staff, $done->payments()->value('id'), 'Done', null);
        $this->asManager();

        $this->assertSame([$waiting->payments()->value('id')], $this->ids('?refund=awaiting_manual'));
        $this->assertSame([$done->payments()->value('id')], $this->ids('?refund=completed'));
        $this->assertSame([$untouched->payments()->value('id')], $this->ids('?refund=none'));
        $this->assertCount(2, $this->ids('?refund=any'));

        $this->getJson('/api/v1/admin/payments?refund=awaiting_manual')
            ->assertJsonPath('meta.awaiting_refunds', 1)
            ->assertJsonPath('data.0.status', 'refund_pending')
            ->assertJsonPath('data.0.refund.status', 'awaiting_manual')
            ->assertJsonPath('data.0.refund.reason', 'Waiting')
            ->assertJsonPath('data.0.refund_channel', 'payway_manual');
    }

    public function test_search_finds_the_order_number_the_references_and_the_customer(): void
    {
        $customer = $this->makeCustomer(['name' => 'Dara Kim', 'email' => 'dara.kim@example.com']);
        $order = $this->onlineOrder($customer);
        $payment = $order->payments()->firstOrFail();
        $other = $this->onlineOrder()->payments()->firstOrFail();
        $this->asManager();

        $this->assertSame([$payment->id], $this->ids('?search='.urlencode($order->order_number)));
        $this->assertSame([$payment->id], $this->ids('?search='.urlencode($payment->merchant_reference)));
        $this->assertSame([$payment->id], $this->ids('?search='.urlencode($payment->provider_reference)));
        $this->assertSame([$payment->id], $this->ids('?search=dara.kim'));
        $this->assertSame([$payment->id], $this->ids('?search=Dara'));
        $this->assertNotContains($other->id, $this->ids('?search=Dara'));
        // % is plain text, not "match everything"
        $this->assertSame([], $this->ids('?search=%25'));
    }

    public function test_the_days_are_phnom_penh_days(): void
    {
        $late = $this->onlineOrder()->payments()->firstOrFail();
        $early = $this->onlineOrder()->payments()->firstOrFail();
        // 20:00 UTC on the 12th is already 03:00 on the 13th in Phnom Penh
        DB::table('payments')->where('id', $late->id)->update(['created_at' => Carbon::parse('2026-12-12 20:00:00', 'UTC')]);
        // 16:00 UTC on the 12th is 23:00 on the 12th in Phnom Penh
        DB::table('payments')->where('id', $early->id)->update(['created_at' => Carbon::parse('2026-12-12 16:00:00', 'UTC')]);
        $this->asManager();

        $this->assertSame([$late->id], $this->ids('?date_from=2026-12-13&date_to=2026-12-13'));
        $this->assertSame([$early->id], $this->ids('?date_from=2026-12-12&date_to=2026-12-12'));
    }

    public function test_it_sorts_by_amount_and_date(): void
    {
        $cheap = $this->onlineOrder(price: 5)->payments()->firstOrFail();
        $dear = $this->onlineOrder(price: 50)->payments()->firstOrFail();
        $this->asManager();

        $this->assertSame([$dear->id, $cheap->id], $this->ids('?sort=amount_desc'));
        $this->assertSame([$cheap->id, $dear->id], $this->ids('?sort=amount_asc'));
        $this->assertSame([$dear->id, $cheap->id], $this->ids('?sort=newest'));
        $this->assertSame([$cheap->id, $dear->id], $this->ids('?sort=oldest'));
    }

    public function test_wrong_filters_are_refused(): void
    {
        $this->asManager();

        $this->getJson('/api/v1/admin/payments?status=stolen&method=bitcoin&gateway=paypal&refund=maybe&sort=random&date_from=13/12/2026&per_page=1000')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status', 'method', 'gateway', 'refund', 'sort', 'date_from', 'per_page']);

        $this->getJson('/api/v1/admin/payments?date_from=2026-12-13&date_to=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_to');
    }

    public function test_the_detail_shows_the_provider_diary_with_safe_fields_only(): void
    {
        $customer = $this->makeCustomer(['email' => 'private.person@example.com', 'phone' => '012345678']);
        $order = $this->onlineOrder($customer);
        $payment = $order->payments()->firstOrFail();
        $payment->update(['gateway' => 'payway']);
        // What a PayWay check saves: the request still holds the customer's details
        $payment->events()->create([
            'type' => 'check',
            'result' => '00 Success!',
            'http_status' => 200,
            'data' => [
                'request' => ['tran_id' => $payment->merchant_reference, 'email' => 'private.person@example.com', 'phone' => '012345678', 'return_url' => 'https://example.com/back'],
                'response' => ['status' => ['code' => '00', 'message' => 'Success!'], 'data' => ['payment_status' => 'APPROVED', 'payment_amount' => 11.5, 'payment_currency' => 'USD', 'apv' => '123456']],
            ],
        ]);
        $this->asManager();

        $response = $this->getJson("/api/v1/admin/payments/{$payment->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.order.order_number', $order->order_number)
            ->assertJsonPath('data.events.0.type', 'check')
            ->assertJsonPath('data.events.0.result', '00 Success!')
            ->assertJsonPath('data.events.0.http_status', 200);

        $details = collect($response->json('data.events.0.details'))->pluck('value', 'key');
        $this->assertSame($payment->merchant_reference, $details['request.tran_id']);
        $this->assertSame('APPROVED', $details['response.data.payment_status']);
        $this->assertSame('11.5', $details['response.data.payment_amount']);
        $this->assertSame('00', $details['response.status.code']);

        // The customer's details and links from the request are never shown in the diary
        $diary = json_encode($response->json('data.events'));
        $this->assertStringNotContainsString('private.person', $diary);
        $this->assertStringNotContainsString('012345678', $diary);
        $this->assertStringNotContainsString('return_url', $diary);
    }

    public function test_the_newest_provider_message_comes_first(): void
    {
        $payment = $this->onlineOrder(pay: false)->payments()->firstOrFail();
        // The check is saved first but happened later: the time decides, not the id
        $check = $payment->events()->create(['type' => 'check', 'result' => 'PENDING']);
        $purchase = $payment->events()->create(['type' => 'purchase', 'result' => '00 Success!']);
        DB::table('payment_events')->where('id', $check->id)->update(['created_at' => now()]);
        DB::table('payment_events')->where('id', $purchase->id)->update(['created_at' => now()->subMinutes(5)]);
        $this->asManager();

        $this->getJson("/api/v1/admin/payments/{$payment->id}")
            ->assertOk()
            ->assertJsonPath('data.events.0.type', 'check')
            ->assertJsonPath('data.events.1.type', 'purchase');
    }

    public function test_a_missing_payment_gives_404(): void
    {
        $this->asManager();

        $this->getJson('/api/v1/admin/payments/999999')->assertNotFound();
    }

    public function test_only_staff_who_may_view_payments_can_open_them(): void
    {
        $payment = $this->onlineOrder()->payments()->firstOrFail();

        $this->getJson('/api/v1/admin/payments')->assertUnauthorized();

        foreach ([$this->makeCustomer(), $this->makeStaff('product_manager'), $this->makeStaff('customer_support')] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/admin/payments')->assertForbidden();
            $this->getJson("/api/v1/admin/payments/{$payment->id}")->assertForbidden();
        }

        // Order Staff may look (payments.view) but not refund
        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->getJson('/api/v1/admin/payments')->assertOk();
        $this->getJson("/api/v1/admin/payments/{$payment->id}")->assertOk();
        $this->postJson("/api/v1/admin/payments/{$payment->id}/refund", ['reason' => 'No'])->assertForbidden();
    }

    public function test_the_list_does_not_ask_the_database_once_per_row(): void
    {
        $this->onlineOrder();
        $this->onlineOrder();
        $this->asManager();
        DB::enableQueryLog();
        $this->getJson('/api/v1/admin/payments')->assertOk();
        $fewRows = count(DB::getQueryLog());

        $this->onlineOrder();
        $this->onlineOrder();
        $this->onlineOrder();
        $this->asManager();
        DB::flushQueryLog();
        $this->getJson('/api/v1/admin/payments')->assertOk()->assertJsonCount(5, 'data');

        $this->assertSame($fewRows, count(DB::getQueryLog()));
    }
}
