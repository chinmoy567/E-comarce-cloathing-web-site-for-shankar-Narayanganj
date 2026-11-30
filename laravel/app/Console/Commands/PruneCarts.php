<?php

namespace App\Console\Commands;

use App\Services\Cart\CartService;
use Illuminate\Console\Command;

class PruneCarts extends Command
{
    protected $signature = 'carts:prune';

    protected $description = 'Mark idle anonymous carts ABANDONED and delete old abandoned ones (spec 09). Run daily by the scheduler.';

    public function handle(CartService $carts): int
    {
        $result = $carts->prune();
        $this->components->info("Abandoned {$result['abandoned']} idle cart(s); deleted {$result['deleted']} old cart(s).");

        return self::SUCCESS;
    }
}
