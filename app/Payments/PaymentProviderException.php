<?php

namespace App\Payments;

use RuntimeException;

// The provider refused to create a payment, or could not be reached
class PaymentProviderException extends RuntimeException {}
