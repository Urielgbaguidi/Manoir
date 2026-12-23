"use client";

import { TriangleAlert } from "lucide-react";
import { useEffect, useState } from "react";
import Modal, { ModalActions, ModalButton } from "@/components/ui/Modal";
import type { Reservation } from "@/lib/api";
import {
  formatStayPeriod,
  isPaidStatus,
  reservationRef,
  reservationTitle,
  todayIso
} from "@/lib/reservationDisplay";

const MIN_REASON = 5;

export default function CancelReservationModal({
  reservation,
  cancelling,
  onClose,
  onConfirm
}: {
  /** Réservation à annuler ; `null` ferme la fenêtre. */
  reservation: Reservation | null;
  cancelling: boolean;
  onClose: () => void;
  /** `reason` : motif du client, demandé pour un séjour déjà payé. */
  onConfirm: (reason?: string) => void;
}) {
  const [reason, setReason] = useState("");
  const [reasonError, setReasonError] = useState("");
  const needsReason = reservation ? isPaidStatus(reservation.status) : false;
  // Séjour payé déjà commencé (dès le jour de l'arrivée).
  const duringStay =
    reservation?.status === "SEJOUR_PAYE" &&
    reservation.check_in.slice(0, 10) <= todayIso(Date.now());

  useEffect(() => {
    setReason("");
    setReasonError("");
  }, [reservation?.id]);

  const confirm = () => {
    if (!needsReason) {
      onConfirm();
      return;
    }
    const text = reason.trim();
    if (text.length < MIN_REASON) {
      setReasonError("Indiquez le motif de votre annulation en quelques mots.");
      return;
    }
    onConfirm(text);
  };

  return (
    <Modal
      open={reservation !== null}
      onClose={onClose}
      busy={cancelling}
      icon={TriangleAlert}
      tone="danger"
      title={duringStay ? "Annuler mon séjour" : "Annuler ma réservation"}
      description={
        reservation
          ? duringStay
            ? `Voulez-vous vraiment arrêter votre séjour ${reservationRef(reservation)} ? Cette action est définitive.`
            : `Voulez-vous vraiment annuler la réservation ${reservationRef(reservation)} ? Cette action est définitive.`
          : undefined
      }
    >
      {reservation && (
        <div className="space-y-4">
          <div className="rounded-xl border border-gold/15 bg-white/5 p-4 text-sm leading-relaxed text-cream/75">
            <p>
              <strong className="text-cream">Appartement :</strong> {reservationTitle(reservation)}
            </p>
            <p>
              <strong className="text-cream">Dates :</strong> {formatStayPeriod(reservation)}
            </p>
          </div>

          {duringStay ? null : needsReason ? (
            <p className="rounded-xl border border-gold/25 bg-gold/[0.08] p-4 text-sm leading-6 text-cream/75">
              Ce séjour est déjà payé. Votre motif est transmis à l&apos;équipe du Manoir, qui vous
              contactera pour la suite.
            </p>
          ) : (
            <p className="rounded-xl border border-olive/25 bg-olive/10 p-4 text-sm text-cream/75">
              Aucun paiement n&apos;a été effectué : l&apos;annulation est sans frais.
            </p>
          )}

          {needsReason && (
            <label className="block">
              <span className="mb-2 block text-sm font-semibold text-[#2C2416]">
                Motif de l&apos;annulation (obligatoire)
              </span>
              <textarea
                rows={4}
                maxLength={1000}
                value={reason}
                onChange={(event) => {
                  setReason(event.target.value);
                  if (reasonError) setReasonError("");
                }}
                aria-required
                aria-invalid={!!reasonError}
                placeholder="Ex. : mon voyage est reporté"
                data-gramm="false"
                data-gramm_editor="false"
                data-enable-grammarly="false"
                data-lt-active="false"
                className="block w-full resize-none rounded-xl border border-[#E3D3C4] bg-white px-4 py-3 text-sm leading-6 text-[#2C2416] caret-[#8B5A2B] outline-none transition placeholder:text-[#9A8B7E] focus:border-[#8B5A2B]/60 focus:ring-4 focus:ring-[#8B5A2B]/15"
              />
              {reasonError && (
                <span role="alert" className="mt-1 block text-xs font-semibold text-[#B5432A]">
                  {reasonError}
                </span>
              )}
            </label>
          )}

          <ModalActions>
            <ModalButton variant="secondary" disabled={cancelling} onClick={onClose}>
              Retour
            </ModalButton>
            <ModalButton variant="danger" disabled={cancelling} onClick={confirm}>
              {cancelling
                ? "Annulation…"
                : duringStay
                  ? "Oui, annuler mon séjour"
                  : "Oui, annuler la réservation"}
            </ModalButton>
          </ModalActions>
        </div>
      )}
    </Modal>
  );
}
