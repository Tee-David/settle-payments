<?php

namespace App\Payments;

use RuntimeException;

/**
 * Something went wrong talking to a payment provider.
 */
abstract class ProviderException extends RuntimeException {}
