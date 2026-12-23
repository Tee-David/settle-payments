<?php

namespace App\Enums;

enum CheckoutStatus: string
{
    /** The payer was sent to the provider's page and has not paid yet. */
    case Pending = 'pending';

    /** The provider confirmed the payment and it is recorded against the invoice. */
    case Completed = 'completed';

    /** The provider's page could not be opened. */
    case Failed = 'failed';
}
