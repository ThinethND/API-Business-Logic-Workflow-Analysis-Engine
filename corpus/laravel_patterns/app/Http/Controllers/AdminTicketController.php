<?php

namespace App\Http\Controllers;

use App\Models\Ticket;

class AdminTicketController extends Controller
{
    public function __invoke(Ticket $ticket)
    {
        $ticket->delete();

        return response()->json(null, 204);
    }
}
