<?php

namespace Ikidnapmyself\DoubleEntryLedger\Anchors;

use Ikidnapmyself\DoubleEntryLedger\Exceptions\AnchorFailed;
use Ikidnapmyself\DoubleEntryLedger\Signing\SignedHead;

/**
 * Somewhere outside the database that keeps a copy of each closed period's heads.
 */
interface Anchor
{
    /**
     * Stores the head and returns where it went. Anchoring the same head again returns the same reference,
     * and a different head for the same period fails.
     *
     * @throws AnchorFailed
     */
    public function anchor(SignedHead $head): string;
}
