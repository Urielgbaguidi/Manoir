<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminTableRequest;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Paiements de tous les clients, en lecture seule : un statut ne change que
 * sur reponse du prestataire (voir PaymentService).
 */
class AdminPaymentController extends Controller
{
    public function index(AdminTableRequest $request): JsonResponse
    {
        $statuses = array_map('strtolower', $request->validated('status') ?? []);
        $from = $request->validated('date_from');
        $to = $request->validated('date_to');

        // Date affichee : celle du paiement, sinon celle de la demande.
        $date = DB::raw('COALESCE(payments.paid_at, payments.created_at)');

        $query = Payment::query()
            ->with([
                'reservation:id,user_id,room_id,category_type,check_in,check_out,status,created_at',
                'reservation.user:id,name,email',
                'reservation.room:id,name,type,apartment_number',
                'reservation.stayVoucher',
                'voucher',
            ])
            ->when($statuses, fn ($q) => $q->whereIn('status', $statuses))
            ->when($from, fn ($q) => $q->whereDate($date, '>=', $from))
            ->when($to, fn ($q) => $q->whereDate($date, '<=', $to));

        if ($search = $request->validated('search')) {
            $term = $request->likeTerm($search);
            $query->where(fn ($q) => $q
                ->where('transaction_id', 'like', $term)
                ->orWhere('provider_reference', 'like', $term)
                ->orWhereHas('voucher', fn ($q) => $q->where('number', 'like', $term))
                ->orWhere('invoice_number', 'like', $term)
                ->orWhereHas('reservation', fn ($q) => $q->matchingSearch($search, $term)));
        }

        $sort = $request->sortColumn([
            'date' => 'date',
            'amount' => 'amount',
            'status' => 'status',
        ], 'date');

        $page = $query->orderBy($sort === 'date' ? $date : $sort, $request->direction())
            ->orderByDesc('id')
            ->paginate($request->perPage());

        // Une prolongation payee n'a pas de bon a elle : sa facture est celle
        // du sejour, mise a jour.
        $page->getCollection()->each(function (Payment $payment): void {
            $payment->setRelation('voucher', $payment->invoiceVoucher());
            $payment->reservation?->unsetRelation('stayVoucher');
        });

        return response()->json($page);
    }
}
