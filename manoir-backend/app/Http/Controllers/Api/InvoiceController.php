<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\RoomCategory;
use App\Services\Payments\PaymentChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function show(Request $request, string $paymentId): JsonResponse
    {
        $payment = Payment::with(['reservation.user', 'reservation.room', 'stayExtension'])
            ->whereHas('reservation', function ($query) use ($request) {
                $query->where('user_id', $request->user()->id);
            })
            ->findOrFail($paymentId);

        // Une facture prouve un paiement : rien pour un essai en attente, en
        // echec ou a rembourser.
        if ($payment->status !== Payment::STATUS_SUCCESS) {
            return response()->json([
                'message' => 'La facture sera disponible après la confirmation de votre paiement.',
            ], 422);
        }

        $reservation = $payment->reservation;
        $user = $reservation->user;
        $room = $reservation->room;
        $extension = $payment->stayExtension;
        // Seulement les nuits reglees par ce paiement : une prolongation repousse
        // le depart de la reservation.
        $periodStart = $extension->previous_check_out ?? $reservation->check_in;
        $periodEnd = $extension->requested_check_out ?? $reservation->initialCheckOut();
        $nights = max(1, (int) $periodStart->diffInDays($periodEnd));
        $category = RoomCategory::where('type', $reservation->category_type ?: $room->type)->first();
        $roomLabel = $this->formatApartmentLabel($room, $category);
        $isDeposit = $payment->payment_type === 'deposit';
        $paymentLabel = match (true) {
            $isDeposit => 'Acompte de réservation',
            $extension !== null => 'Prolongation de séjour',
            default => 'Séjour',
        };
        $total = (int) $payment->amount;
        $unitPrice = $isDeposit
            ? (int) $reservation->deposit_daily_rate
            : (int) round($total / $nights);
        $quantity = $isDeposit && $unitPrice > 0
            ? (int) round($total / $unitPrice)
            : $nights;

        return response()->json([
            'invoice' => [
                'invoice_number' => $payment->invoice_number,
                'invoice_date' => ($payment->paid_at ?? $payment->updated_at)->format('d/m/Y H:i'),
                'payment_type' => $paymentLabel,
                'payment_method' => match ($payment->method) {
                    PaymentChannel::METHOD_CARD => 'Carte',
                    PaymentChannel::METHOD_MOBILE => 'Mobile',
                    PaymentChannel::METHOD_WALLET => 'Wallet',
                    default => '—',
                },
                'transaction_id' => $payment->transaction_id,
                'hotel' => [
                    'name' => mb_strtoupper((string) config('manoir.name')),
                    'tagline' => 'Ce lieu a été façonné par des mains, porté par des cœurs...',
                    'address' => config('manoir.address'),
                    'phone' => implode(' / ', config('manoir.phones', [])),
                ],
                'client' => [
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone ?? 'Non renseigné',
                ],
                'reservation' => [
                    'room_name' => $roomLabel,
                    'room_type' => $reservation->category_type ?: $room->type,
                    'check_in' => $periodStart->format('d/m/Y'),
                    'check_out' => $periodEnd->format('d/m/Y'),
                    'nights' => $nights,
                    'guests' => $reservation->guests,
                ],
                'pricing' => [
                    'description' => $paymentLabel === 'Séjour' ? 'Frais de séjour' : $paymentLabel,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                    'quantity_label' => $isDeposit ? 'Nombre de jours' : 'Nombre de nuits',
                    'total' => $total,
                ],
            ],
        ]);
    }

    private function formatApartmentLabel($room, ?RoomCategory $category): string
    {
        $label = match ($category?->type ?? $room->type) {
            'vip' => $room->name,
            'deux_chambres' => '2 Chambres',
            'une_chambre' => '1 Chambre',
            default => $category?->label ?? $room->name,
        };

        return $room->apartment_number
            ? "Appartement N°{$room->apartment_number} — {$label}"
            : ($category?->label ?? $room->name);
    }
}
