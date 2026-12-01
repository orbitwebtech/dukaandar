<?php

use App\Models\Customer;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Canonicalise existing customer WhatsApp numbers to "+<code><national>" so
     * the new country-code picker can parse them and wa.me links stay valid.
     */
    public function up(): void
    {
        // withoutGlobalScopes(): every row as the table is at THIS point of the migration history. The Customer model
        // later gained SoftDeletes (000040, Orders audit C2), whose scope reads customers.deleted_at - a column that
        // does not exist yet when this migration runs on a fresh database. No behaviour change: nothing is deleted yet.
        Customer::withoutGlobalScopes()->chunkById(200, function ($customers) {
            foreach ($customers as $customer) {
                $normalized = Customer::normalizeWhatsapp($customer->whatsapp);

                if ($normalized === '' || $normalized === $customer->whatsapp) {
                    continue;
                }

                // Respect the (store_id, whatsapp) unique constraint — skip on clash.
                $clash = Customer::withoutGlobalScopes()->where('store_id', $customer->store_id)
                    ->where('whatsapp', $normalized)
                    ->where('id', '!=', $customer->id)
                    ->exists();

                if ($clash) {
                    continue;
                }

                $customer->whatsapp = $normalized;
                $customer->saveQuietly();
            }
        });
    }

    public function down(): void
    {
        // Normalisation is not reversible.
    }
};
