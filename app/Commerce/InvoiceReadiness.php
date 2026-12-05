<?php
namespace App\Commerce;

use Illuminate\Support\Facades\Route;
use Lunar\Models\{Channel, Country, Currency, CustomerGroup, Language, ProductType, TaxClass, TaxZone};

class InvoiceReadiness
{
    public static function ready(): bool
    {
        if (config('commerce.mode') !== 'invoice' || !config('storefront.inertia')) return false;
        $transport = config('mail.mailers.'.config('commerce.mailer').'.transport');
        if (!in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend'], true)) return false;
        try {
            return Route::has('password.reset') && Route::has('customer.verify')
                && Currency::where('code', 'RUB')->where('enabled', true)->where('decimal_places', 2)->exists()
                && Channel::where('handle', 'altech-prototype')->exists()
                && CustomerGroup::where('handle', 'altech-guests')->exists()
                && Language::where('code', 'ru')->exists()
                && ProductType::where('name', 'Алтех — прайс')->exists()
                && TaxClass::where('name', 'Прайсовая цена — прототип')->exists()
                && TaxZone::where('name', 'Прототип без выделения налогов')->where('active', true)->exists()
                && Country::where('iso2', 'RU')->exists();
        } catch (\Throwable) { return false; }
    }
}
