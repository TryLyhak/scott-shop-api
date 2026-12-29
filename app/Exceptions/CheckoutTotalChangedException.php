<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

// The real total is not the one the customer saw on the checkout page. Thrown inside the checkout
// transaction, so everything is rolled back. Laravel calls render() to make the answer.
// It is a normal answer and not an error of ours, so it is not written to the log.
class CheckoutTotalChangedException extends RuntimeException implements ShouldntReport
{
    public function __construct(private int $expectedCents, private int $totalCents)
    {
        parent::__construct('The checkout total has changed.');
    }

    public function render(): JsonResponse
    {
        $message = __('shop.checkout.total_changed');

        return response()->json([
            'message' => $message,
            // The checkout page looks for this code, never for the (translated) message
            'code' => 'checkout_total_changed',
            'errors' => ['expected_total' => [$message]],
            'data' => [
                'expected_total' => $this->expectedCents / 100, // what the customer saw
                'total' => $this->totalCents / 100, // what the order costs now
            ],
        ], 422);
    }
}
