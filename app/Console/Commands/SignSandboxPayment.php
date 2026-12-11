<?php

namespace App\Console\Commands;

use App\Models\Payment;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class SignSandboxPayment extends Command
{
    protected $signature = 'payments:sign {merchant_reference} {--provider=} {--amount=}';

    protected $description = 'Simulated mode only: print a signed confirmation body for testing the payment route';

    public function handle(): int
    {
        if (config('payments.mode') !== 'simulated') {
            $this->error('This command only works in simulated mode (PAYMENT_MODE=simulated).');

            return self::FAILURE;
        }

        $secret = (string) config('payments.sandbox_secret');
        if ($secret === '') {
            $this->error('PAYMENT_SANDBOX_SECRET is empty in .env.');

            return self::FAILURE;
        }

        $payment = Payment::where('merchant_reference', $this->argument('merchant_reference'))->first();
        if (! $payment) {
            $this->error('No payment with that reference.');

            return self::FAILURE;
        }

        $body = json_encode([
            'merchant_reference' => $payment->merchant_reference,
            'provider_reference' => $this->option('provider') ?: 'SBX-'.Str::upper(Str::random(12)),
            'amount' => $this->option('amount') !== null ? (float) $this->option('amount') : (float) $payment->amount,
            'status' => 'paid',
        ], JSON_UNESCAPED_SLASHES);

        $this->line('Body (paste exactly as it is, on one line):');
        $this->line($body);
        $this->newLine();
        $this->line('X-Signature header:');
        $this->line(hash_hmac('sha256', $body, $secret));

        return self::SUCCESS;
    }
}
