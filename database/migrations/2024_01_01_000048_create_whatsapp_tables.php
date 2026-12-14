<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp W1 (approved 2026-12-11): each store connects its own WhatsApp Business app number to the WhatsApp Cloud API
 * in coexistence mode (Meta Embedded Signup), so the website sends invoices, review requests and coupons from the number
 * the shop keeps using in the WhatsApp Business app.
 *  - whatsapp_accounts: the connected number, one per store; a number belongs to one store at a time. The row is deleted
 *    on disconnect (the store can connect again at any time). The access token is stored encrypted (model cast).
 *  - whatsapp_templates: the three message templates the app creates on the store's WhatsApp Business account (purpose
 *    invoice / review / coupon) and their Meta review status.
 *  - whatsapp_messages: one row per message the website sends, with its delivery status (Meta's webhook, W2).
 * Status / type columns are strings, not ENUMs (see 000044). Not the same tables as the old origin/staging branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('waba_id', 64);
            $table->string('phone_number_id', 64)->unique();
            $table->string('display_phone_number', 32)->nullable();
            $table->string('verified_name')->nullable();
            $table->text('access_token');                                 // encrypted cast; never sent to the browser
            $table->string('status', 20)->default('pending');             // pending | connected
            $table->boolean('is_coexistence')->default(false);            // the number stays on the WhatsApp Business app
            $table->timestamp('contacts_sync_requested_at')->nullable();  // coexistence: Meta allows each sync once, within 24 hours
            $table->timestamp('history_sync_requested_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 20);                                // invoice | review | coupon
            $table->string('name', 100);
            $table->string('language', 12);
            $table->string('category', 20)->nullable();                   // as Meta assigned it (UTILITY / MARKETING)
            $table->string('status', 20)->default('PENDING');             // Meta's status, or FAILED when it could not be submitted
            $table->string('meta_template_id', 64)->nullable();
            $table->string('rejected_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'purpose', 'language']);
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 20);                                // invoice | review | coupon
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('coupon_issuance_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who sent it; null = sent automatically
            $table->string('to_wa_id', 20);                               // digits only, no "+"
            $table->string('template_name', 100)->nullable();
            $table->string('language', 12)->nullable();
            $table->json('params')->nullable();                           // the template values, kept for a retry
            $table->string('wamid', 128)->nullable()->unique();           // Meta's message id: webhooks arrive at least once
            $table->string('status', 20)->default('queued');              // queued | sent | delivered | read | failed
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('error_code', 20)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'order_id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        // The message log is the only record of what was sent to customers. A connection or a template can be made again
        // (connect the number again), so those two tables never block.
        if (Schema::hasTable('whatsapp_messages') && DB::table('whatsapp_messages')->exists()) {
            throw new RuntimeException('Cannot roll back: stores have sent WhatsApp messages (whatsapp_messages rows). Restore from the database backup instead.');
        }

        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_templates');
        Schema::dropIfExists('whatsapp_accounts');
    }
};
