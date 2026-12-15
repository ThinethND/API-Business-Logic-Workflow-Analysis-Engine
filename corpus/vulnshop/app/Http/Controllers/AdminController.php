<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    public function listUsers(Request $request)
    {
        return response()->json(User::paginate(50));
    }

    public function suspendUser(Request $request, $id)
    {
        $user = User::findOrFail($id);

        if ($user->status !== 'active') {
            return response()->json(['error' => 'Only active users can be suspended'], 409);
        }

        $user->status = 'suspended';
        $user->save();

        return response()->json($user);
    }

    public function deleteUser(Request $request, $id)
    {
        $user = User::findOrFail($id);
        $user->status = 'deleted';
        $user->save();

        return response()->json(null, 204);
    }
}
