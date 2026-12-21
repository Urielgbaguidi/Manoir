<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Services\DocumentLogo;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class AdminReservationReportController extends Controller
{
    public function download(Request $request): Response
    {
        $data = $request->validate([
            'reservation_ids' => 'required|array|min:1|max:500',
            'reservation_ids.*' => 'required|integer|distinct',
            'filter_label' => 'nullable|string|max:100',
            'search' => 'nullable|string|max:255',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
        ]);

        $reservationsById = Reservation::with(['user', 'room'])
            ->whereIn('id', $data['reservation_ids'])
            ->get()
            ->keyBy('id');

        // Une seule requete pour toute la liste, au lieu d'une par reservation.
        if ($reservationsById->count() !== count($data['reservation_ids'])) {
            throw ValidationException::withMessages([
                'reservation_ids' => 'Une des réservations demandées n\'existe pas. Actualisez la liste puis réessayez.',
            ]);
        }

        $reservations = collect($data['reservation_ids'])
            ->map(fn (int $id) => $reservationsById->get($id));

        $exportedAt = now();
        $reference = 'RAP-'.$exportedAt->format('Ymd-His');
        $depositTotal = $reservations->sum(
            fn (Reservation $reservation) => (int) ($reservation->deposit_amount ?? $reservation->total_price ?? 0)
        );
        $stayTotal = $reservations->sum(fn (Reservation $reservation) => (int) ($reservation->stay_amount ?? 0));

        $pdf = Pdf::loadView('admin.reservations-report', [
            'reservations' => $reservations,
            'exportedAt' => $exportedAt,
            'exportedBy' => $request->user(),
            'reference' => $reference,
            'filterLabel' => $data['filter_label'] ?? 'Toutes',
            'search' => $data['search'] ?? null,
            'dateFrom' => $data['date_from'] ?? null,
            'dateTo' => $data['date_to'] ?? null,
            'depositTotal' => $depositTotal,
            'stayTotal' => $stayTotal,
            'logoDataUri' => DocumentLogo::dataUri(),
        ])->setPaper('a4', 'landscape');

        return $pdf->download("rapport-reservations-{$exportedAt->format('Y-m-d-His')}.pdf");
    }
}
