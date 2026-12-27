<?php

namespace App\Events;

use App\Models\CancellationRequest;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A client asked to cancel a service. The service still runs until staff end it.
 */
class CancellationRequested
{
    use Dispatchable;

    public function __construct(public CancellationRequest $cancellation) {}
}
