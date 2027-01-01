<?php

namespace App\Http\Controllers;

use App\Http\Requests\ShowInvoiceRequest;
use App\Models\Invoice;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function index(Request $request)
    {
        return response()->json($request->user()->invoices()->get());
    }

    public function show(ShowInvoiceRequest $request, Invoice $invoice)
    {
        return response()->json($invoice);
    }

    public function destroy(Request $request, Invoice $invoice)
    {
        $invoice->delete();

        return response()->json(null, 204);
    }
}
