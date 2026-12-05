<?php
namespace App\Console\Commands;

use App\Commerce\PrototypeSetup;
use Illuminate\Console\Command;

class SetupInvoiceStorefront extends Command
{
    protected $signature = 'commerce:setup-invoice';
    protected $description = 'Initialize reference data for approved invoice requests; no products, customers or orders';

    public function handle(PrototypeSetup $setup): int
    {
        if (config('commerce.mode') !== 'invoice') {
            $this->error('Set COMMERCE_MODE=invoice for the approved invoice-request workflow first.');
            return self::FAILURE;
        }
        // Preserve legacy handles and lookup names so existing carts remain compatible.
        $setup->run();
        $this->info('Invoice request reference data initialized; no customer orders created.');
        return self::SUCCESS;
    }
}
