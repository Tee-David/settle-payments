<?php

namespace App\Enums;

enum WebhookStatus: string
{
    /** Stored and waiting for the queue. */
    case Received = 'received';

    /** The payment was confirmed with the provider and recorded against the invoice. */
    case Processed = 'processed';

    /** The payment was already recorded, by an earlier delivery of the same news. */
    case Duplicate = 'duplicate';

    /** Not about a successful charge, so there was nothing to do. */
    case Ignored = 'ignored';

    /** Money may have moved, but it did not match a checkout. A person has to look at it. */
    case Unmatched = 'unmatched';

    /** The provider could not be reached after every retry. */
    case Failed = 'failed';

    /** True once nothing more will happen to the event without a person. */
    public function isFinal(): bool
    {
        return ! in_array($this, [self::Received, self::Failed], true);
    }
}
