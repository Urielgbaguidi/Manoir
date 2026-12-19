<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\StayVoucherController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminTableRequest;
use App\Models\StayVoucher;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Factures (Bons de Sejour) de tous les clients : liste et PDF.
 */
class AdminVoucherController extends Controller
{
    public function index(AdminTableRequest $request): JsonResponse
    {
        $query = StayVoucher::query()
            ->with([
                'reservation:id,user_id,room_id,category_type,check_in,check_out,status,created_at',
                'reservation.user:id,name,email',
                'reservation.room:id,name,type,apartment_number',
            ])
            ->when($request->validated('date_from'), fn ($q, $from) => $q->whereDate('issued_at', '>=', $from))
            ->when($request->validated('date_to'), fn ($q, $to) => $q->whereDate('issued_at', '<=', $to));

        if ($search = $request->validated('search')) {
            $term = $request->likeTerm($search);
            $query->where(fn ($q) => $q
                ->where('number', 'like', $term)
                ->orWhere('transaction_reference', 'like', $term)
                ->orWhereHas('reservation', fn ($q) => $q->matchingSearch($search, $term)));
        }

        $sort = $request->sortColumn([
            'issued_at' => 'issued_at',
            'number' => 'number',
            'amount' => 'amount',
        ], 'issued_at');

        return response()->json(
            $query->orderBy($sort, $request->direction())->orderByDesc('id')->paginate($request->perPage())
        );
    }

    public function download(string $id, StayVoucherController $vouchers): Response
    {
        return $vouchers->renderPdf(StayVoucher::findOrFail($id));
    }
}
