<?php

namespace Ikidnapmyself\DoubleEntryLedger\Tests\Support;

use Illuminate\Database\Eloquent\Model;

class Actor extends Model
{
    public $timestamps = false;

    protected $fillable = ['name'];
}
