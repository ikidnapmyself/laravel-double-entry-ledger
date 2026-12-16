<?php

namespace Ikidnapmyself\DoubleEntryLedger\Accounts;

use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;

final readonly class Line
{
    /**
     * @param  int  $amount  in the currency's minor unit, signed
     * @param  bool  $overdraws  lets this line take an account below 0 that otherwise can't go there
     */
    public function __construct(public LedgerAccount $account, public int $amount, public bool $overdraws = false) {}
}
