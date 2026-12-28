"use client";

import { CalendarRange } from "lucide-react";
import { useEffect, useState } from "react";
import Modal, { ModalActions, ModalButton } from "@/components/ui/Modal";
import { useToast } from "@/context/ToastContext";
import { api, type Reservation } from "@/lib/api";
import {
  addDaysIso,
  countNights,
  formatCurrency,
  reservationTitle,
  todayIso
} from "@/lib/reservationDisplay";
import GuestsInput, { MAX_GUESTS, MIN_GUESTS, parseGuests } from "./GuestsInput";

const fieldClass =
  "block w-full rounded-xl border border-[#E3D3C4] bg-white px-4 py-3 text-base text-[#2C2416] caret-[#8B5A2B] outline-none transition placeholder:text-[#9A8B7E] focus:border-[#8B5A2B]/60 focus:ring-4 focus:ring-[#8B5A2B]/15 md:text-sm";
const labelClass = "mb-2 block text-sm font-semibold text-[#2C2416]";

/**
 * Modification d'une demande encore en attente de validation : dates,
 * voyageurs et demandes spéciales. L'appartement reste le même ; le serveur
 * revérifie la disponibilité et recalcule le prix.
 */
export default function EditReservationModal({
  reservation,
  onClose,
  onSaved
}: {
  /** Demande à modifier ; `null` ferme la fenêtre. */
  reservation: Reservation | null;
  onClose: () => void;
  onSaved: (reservation: Reservation) => void;
}) {
  const { showToast } = useToast();
  const [checkIn, setCheckIn] = useState("");
  const [checkOut, setCheckOut] = useState("");
  const [guests, setGuests] = useState("1");
  const [specialRequests, setSpecialRequests] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!reservation) return;
    setCheckIn(reservation.check_in.slice(0, 10));
    setCheckOut(reservation.check_out.slice(0, 10));
    setGuests(String(reservation.guests || 1));
    setSpecialRequests(reservation.special_requests ?? "");
    setError(
      reservation.check_in.slice(0, 10) < todayIso()
        ? "Votre date d'arrivée est passée : choisissez de nouvelles dates."
        : ""
    );
  }, [reservation]);

  const today = todayIso();
  // Départ au plus tôt le lendemain de l'arrivée, et jamais avant demain :
  // une demande dont l'arrivée est déjà passée ne doit pas ouvrir les jours écoulés.
  const tomorrow = addDaysIso(today, 1);
  const dayAfterCheckIn = checkIn ? addDaysIso(checkIn, 1) : tomorrow;
  const minCheckOut = dayAfterCheckIn > tomorrow ? dayAfterCheckIn : tomorrow;
  const capacity = reservation?.room?.max_occupants;
  const pricePerNight = Number(reservation?.room?.base_price ?? 0);
  const nights = checkIn && checkOut && checkOut > checkIn ? countNights(checkIn, checkOut) : 0;

  const submit = async () => {
    if (!reservation) return;
    if (!checkIn || !checkOut) {
      setError("Choisissez vos dates d'arrivée et de départ.");
      return;
    }
    if (checkIn < today) {
      setError("La date d'arrivée ne peut pas être dans le passé.");
      return;
    }
    if (checkOut <= checkIn) {
      setError("La date de départ doit être après la date d'arrivée.");
      return;
    }
    const guestCount = parseGuests(guests);
    if (guestCount === null) {
      setError(`Indiquez un nombre de voyageurs entre ${MIN_GUESTS} et ${MAX_GUESTS}.`);
      return;
    }

    setSaving(true);
    setError("");
    try {
      const response = await api.updateReservation(reservation.id, {
        check_in: checkIn,
        check_out: checkOut,
        guests: guestCount,
        special_requests: specialRequests.trim() || undefined
      });
      showToast(response.message, "success");
      onSaved(response.reservation);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Votre demande n'a pas pu être modifiée.");
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal
      open={reservation !== null}
      onClose={onClose}
      busy={saving}
      icon={CalendarRange}
      title="Modifier ma demande"
      description={
        reservation
          ? `${reservationTitle(reservation)}. Votre demande est encore en attente : vous pouvez changer vos dates.`
          : undefined
      }
    >
      {reservation && (
        <div className="space-y-5">
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="block">
              <span className={labelClass}>Arrivée</span>
              <input
                type="date"
                min={today}
                value={checkIn}
                onChange={(event) => {
                  const value = event.target.value;
                  setCheckIn(value);
                  // Départ toujours après l'arrivée.
                  if (value && checkOut <= value) setCheckOut(addDaysIso(value, 1));
                  if (error) setError("");
                }}
                className={fieldClass}
              />
            </label>
            <label className="block">
              <span className={labelClass}>Départ</span>
              <input
                type="date"
                min={minCheckOut}
                value={checkOut}
                onChange={(event) => {
                  setCheckOut(event.target.value);
                  if (error) setError("");
                }}
                className={fieldClass}
              />
            </label>
          </div>

          <label className="block">
            <span className={labelClass}>Voyageurs</span>
            <GuestsInput
              value={guests}
              onChange={(value) => {
                setGuests(value);
                if (error) setError("");
              }}
              className={fieldClass}
            />
            <span className="mt-1.5 block text-xs text-[#7A6B5D]">
              De {MIN_GUESTS} à {MAX_GUESTS} voyageurs.
              {capacity
                ? ` Appartement prévu pour ${capacity} personne${capacity > 1 ? "s" : ""}.`
                : ""}
            </span>
          </label>

          <label className="block">
            <span className={labelClass}>Demandes spéciales (facultatif)</span>
            <textarea
              rows={3}
              maxLength={1000}
              value={specialRequests}
              onChange={(event) => setSpecialRequests(event.target.value)}
              placeholder="Heure d'arrivée, lit bébé…"
              data-gramm="false"
              data-gramm_editor="false"
              data-enable-grammarly="false"
              data-lt-active="false"
              className={`${fieldClass} resize-none leading-6`}
            />
          </label>

          {nights > 0 && pricePerNight > 0 && (
            <div className="flex items-center justify-between rounded-xl border border-[#EADBCD] bg-[#FBF6F1] px-4 py-3">
              <span className="text-sm text-[#7A6B5D]">
                {nights} nuit{nights > 1 ? "s" : ""}
              </span>
              <span className="text-base font-semibold text-[#2C2416]">
                {formatCurrency(nights * pricePerNight)}
              </span>
            </div>
          )}

          <p className="text-xs leading-5 text-[#7A6B5D]">
            L&apos;équipe du Manoir est prévenue de la modification et valide ensuite votre demande.
          </p>

          {error && <p className="text-xs font-semibold text-[#B5432A]">{error}</p>}

          <ModalActions className="mt-0">
            <ModalButton variant="secondary" disabled={saving} onClick={onClose}>
              Annuler
            </ModalButton>
            <ModalButton disabled={saving} onClick={submit}>
              {saving ? "Enregistrement…" : "Enregistrer les modifications"}
            </ModalButton>
          </ModalActions>
        </div>
      )}
    </Modal>
  );
}
