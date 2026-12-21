<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Room;
use Illuminate\Http\JsonResponse;

class RoomController extends Controller
{
    public function show(string $slug): JsonResponse
    {
        $room = Room::where('slug', $slug)->firstOrFail();

        return response()->json($room);
    }
}
