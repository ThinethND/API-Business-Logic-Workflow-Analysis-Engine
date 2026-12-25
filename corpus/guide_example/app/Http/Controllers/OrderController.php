<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function store(Request $request)
    {
        $order = Order::create([
            'user_id' => $request->user()->id,
            'total'   => $request->input('total'),
            'status'  => 'created',
        ]);

        return response()->json($order, 201);
    }

    public function pay(Request $request, Order $order)
    {
        if ($order->user_id !== $request->user()->id) {
            abort(403);
        }
        if ($order->status !== 'created') {
            abort(409, 'Order must be created before it can be paid');
        }

        $order->status = 'paid';
        $order->save();

        return response()->json($order);
    }

    public function ship(Request $request, Order $order)
    {
        $order->status = 'shipped';
        $order->save();

        return response()->json($order);
    }

    public function refund(Request $request, Order $order)
    {
        $order->status = 'refunded';
        $order->save();

        return response()->json($order);
    }

    public function show(Request $request, Order $order)
    {
        return response()->json($order);
    }
}
