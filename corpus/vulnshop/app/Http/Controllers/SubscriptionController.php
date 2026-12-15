<?php

namespace App\Http\Controllers;

use App\Models\Subscription;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function activate(Request $request, $id)
    {
        $subscription = Subscription::findOrFail($id);
        $this->authorize('update', $subscription);

        if ($subscription->status !== 'trial') {
            return response()->json(['error' => 'Cannot activate from current state'], 409);
        }

        $subscription->status = 'active';
        $subscription->save();

        return response()->json($subscription);
    }

    public function cancel(Request $request, $id)
    {
        $subscription = Subscription::findOrFail($id);

        if ($subscription->status !== 'active') {
            return response()->json(['error' => 'Cannot cancel from current state'], 409);
        }

        $subscription->status = 'cancelled';
        $subscription->save();

        return response()->json(['message' => 'Subscription cancelled']);
    }
}
