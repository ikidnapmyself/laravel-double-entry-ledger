<?php

namespace Ikidnapmyself\DoubleEntryLedger\Periods;

enum PeriodStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
