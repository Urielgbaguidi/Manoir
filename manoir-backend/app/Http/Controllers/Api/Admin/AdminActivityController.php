<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminTableRequest;
use App\Models\Activity;
use App\Models\Room;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * Journal d'activite, en lecture seule, reserve au super administrateur : qui
 * a cree, modifie ou supprime quoi.
 */
class AdminActivityController extends Controller
{
    public function index(AdminTableRequest $request): JsonResponse
    {
        $types = array_intersect_key(Activity::TYPES, array_flip($request->validated('status') ?? []));

        $query = Activity::query()
            ->withNames()
            ->when($request->validated('status'), fn ($q) => $q->whereIn('subject_type', array_values($types)))
            ->when($request->validated('date_from'), fn ($q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when($request->validated('date_to'), fn ($q, $to) => $q->whereDate('created_at', '<=', $to));

        if ($search = $request->validated('search')) {
            $term = $request->likeTerm($search);
            $query->whereHasMorph('causer', [User::class], fn ($q) => $q
                ->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term)));
        }

        $page = $query
            ->orderBy($request->sortColumn(['created_at' => 'created_at'], 'created_at'), $request->direction())
            ->orderByDesc('id')
            ->paginate($request->perPage());

        $apartments = Room::pluck('apartment_number', 'id');

        return response()->json($page->through(fn (Activity $activity) => $activity->toJournalArray($apartments)));
    }
}
