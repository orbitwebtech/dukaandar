<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\InvoicePdf;
use Illuminate\Http\Request;

class PublicInvoiceController extends Controller
{
    public function show(Request $request, Order $order)
    {
        // WhatsApp W2: the same document as the in-app invoice and the one sent on WhatsApp
        return InvoicePdf::make($order)->stream(InvoicePdf::filename($order));
    }
}
