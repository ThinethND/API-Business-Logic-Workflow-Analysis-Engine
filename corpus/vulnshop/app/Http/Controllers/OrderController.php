<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        return response()->json($request->user()->orders()->get());
    }

    public function show(Request $request, $id)
    {
        $order = Order::findOrFail($id);

        return response()->json($order);
    }

    public function pay(Request $request, $id)
    {
        $order = Order::findOrFail($id);

        if ($order->user_id !== $request->user()->id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        if ($order->status !== 'pending') {
            return response()->json(['error' => 'Order is not awaiting payment'], 409);
        }

        $order->status = 'paid';
        $order->save();

        return response()->json($order);
    }

    public function cancel(Request $request, $id)
    {
        $order = Order::findOrFail($id);

        if ($order->user_id !== $request->user()->id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $order->status = 'cancelled';
        $order->save();

        return response()->json(['message' => 'Order cancelled']);
    }

    public function ship(Request $request, $id)
    {
        $order = Order::findOrFail($id);

        if ($order->status !== 'paid') {
            return response()->json(['error' => 'Only paid orders can be shipped'], 409);
        }

        $order->status = 'shipped';
        $order->save();

        return response()->json($order);
    }

    public function refund(Request $request, $id)
    {
        $order = Order::findOrFail($id);

        abort_if($order->status !== 'shipped', 409, 'Only shipped orders can be refunded');

        $order->status = 'refunded';
        $order->save();

        return response()->json($order);
    }
}
