<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Review suggestion (approved 2026-12-16, built-in writer - no AI service): a short Google review the shop suggests to the
 * customer of an order. The review request (WhatsApp template or wa.me) links to a public page (/r/{token}) where the
 * customer copies the text and opens the shop's Google review link. One row per order: "Try another" replaces the text,
 * the link (token) stays the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who suggested / last changed it
            $table->string('token', 64)->unique();                                  // the public page's link
            $table->text('text');
            $table->timestamp('sent_at')->nullable();                               // last sent to the customer
            $table->timestamp('opened_at')->nullable();                             // the customer first opened the page
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_drafts');
    }
};
