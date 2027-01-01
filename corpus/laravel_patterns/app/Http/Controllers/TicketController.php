<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignTicketRequest;
use App\Models\Ticket;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    public function close(Request $request, Ticket $ticket)
    {
        if ($ticket->user_id !== $request->user()->id) {
            abort(403);
        }
        if ($ticket->status !== 'open') {
            abort(409, 'Only open tickets can be closed');
        }

        $ticket->status = 'closed';
        $ticket->save();

        return response()->json($ticket);
    }

    public function reopen(Request $request, Ticket $ticket)
    {
        if ($ticket->user_id !== $request->user()->id) {
            abort(403);
        }

        $ticket->status = 'open';
        $ticket->save();

        return response()->json($ticket);
    }

    public function assign(AssignTicketRequest $request, Ticket $ticket)
    {
        abort_if($ticket->status !== 'open', 409, 'Only open tickets can be assigned');

        $ticket->status = 'assigned';
        $ticket->assignee_id = $request->input('assignee_id');
        $ticket->save();

        return response()->json($ticket);
    }
}
