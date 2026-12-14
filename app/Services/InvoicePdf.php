<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Store;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * The invoice PDF - one document for the in-app view / download, the public signed link and (WhatsApp W2) the file sent
 * on WhatsApp. WhatsApp W1: also the sample document Meta's reviewers see when the invoice template is submitted.
 */
class InvoicePdf
{
    /** The order's invoice (the invoices.pdf view with the store's settings, A4); ->stream(), ->download() or ->output(). */
    public static function make(Order $order): \Barryvdh\DomPDF\PDF
    {
        $order->loadMissing('customer', 'items.product', 'items.variant', 'store');
        $settings = collect($order->store->settings)->pluck('value', 'key');

        return Pdf::loadView('invoices.pdf', [
            'order' => $order,
            'settings' => $settings,
        ])->setPaper('a4');
    }

    public static function filename(Order $order): string
    {
        return "Invoice-{$order->order_number}.pdf";
    }

    /**
     * A one-page stand-in invoice with the shop's name. Deliberately not the real invoice view: that one embeds full font
     * files (hundreds of KB) and uploading it in a web request is slow on shared hosting; a core PDF font keeps this ~2 KB.
     */
    public static function sample(Store $store): string
    {
        $shopName = e($store->getSetting('shop_name') ?: $store->name);

        return Pdf::loadHTML(<<<HTML
            <html><body style="font-family: sans-serif; padding: 40px;">
                <h2 style="margin:0 0 4px">{$shopName}</h2>
                <p style="margin:0 0 24px; color:#555">Invoice ORD-0001</p>
                <table width="100%" cellpadding="6" style="border-collapse: collapse">
                    <tr style="background:#f2f2f2"><th align="left">Item</th><th align="right">Qty</th><th align="right">Amount</th></tr>
                    <tr><td>Cotton Kurta</td><td align="right">1</td><td align="right">599.00</td></tr>
                    <tr><td>Silk Dupatta</td><td align="right">1</td><td align="right">399.00</td></tr>
                    <tr><td colspan="2" align="right"><b>Total</b></td><td align="right"><b>998.00</b></td></tr>
                </table>
                <p style="margin-top:28px; color:#555">Thank you for shopping with us.</p>
            </body></html>
            HTML)->setPaper('a4')->output();
    }
}
