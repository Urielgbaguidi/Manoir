"use client";

import { Star } from "lucide-react";
import { useEffect, useState } from "react";
import Modal, { ModalActions, ModalButton } from "@/components/ui/Modal";
import { useToast } from "@/context/ToastContext";
import { api, type Reservation, type Review } from "@/lib/api";
import { formatStayPeriod, reservationTitle } from "@/lib/reservationDisplay";
import { RATING_LABELS } from "@/lib/reviews";
import { cn } from "@/lib/utils";

const MIN_COMMENT = 10;
const MAX_COMMENT = 1000;

/**
 * Avis sur un séjour : une note de 1 à 5 étoiles et un commentaire. Le même
 * formulaire sert à modifier l'avis pendant le séjour.
 */
export default function ReviewModal({
  reservation,
  onClose,
  onSaved
}: {
  /** Séjour à noter ; `null` ferme la fenêtre. */
  reservation: Reservation | null;
  onClose: () => void;
  /** `canEdit` : l'avis reste modifiable, le séjour n'est pas terminé. */
  onSaved: (review: Review, canEdit: boolean) => void;
}) {
  const { showToast } = useToast();
  const [rating, setRating] = useState(0);
  const [hovered, setHovered] = useState(0);
  const [comment, setComment] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  // Avis existant : le formulaire s'ouvre prérempli.
  useEffect(() => {
    if (!reservation) return;
    setRating(reservation.review?.rating ?? 0);
    setComment(reservation.review?.comment ?? "");
    setHovered(0);
    setError("");
  }, [reservation]);

  const submit = async () => {
    if (!reservation) return;
    const text = comment.trim();
    if (rating < 1) {
      setError("Choisissez une note de 1 à 5 étoiles.");
      return;
    }
    if (text.length < MIN_COMMENT) {
      setError(`Votre commentaire doit contenir au moins ${MIN_COMMENT} caractères.`);
      return;
    }

    setSaving(true);
    setError("");
    try {
      const response = await api.saveReview(reservation.id, { rating, comment: text });
      showToast(response.message, "success");
      onSaved(response.review, response.can_review);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Votre avis n'a pas pu être envoyé.");
    } finally {
      setSaving(false);
    }
  };

  const shown = hovered || rating;

  return (
    <Modal
      open={reservation !== null}
      onClose={onClose}
      busy={saving}
      title={reservation?.review ? "Modifier mon avis" : "Donner mon avis"}
      description={
        reservation
          ? `${reservationTitle(reservation)}, séjour du ${formatStayPeriod(reservation)}`
          : undefined
      }
    >
      {reservation && (
        <div className="space-y-5">
          <fieldset>
            <legend className="mb-2 text-sm font-semibold text-[#2C2416]">Votre note</legend>
            <div className="flex items-center gap-3">
              <div
                role="radiogroup"
                aria-label="Note sur 5 étoiles"
                className="flex items-center gap-1"
                onMouseLeave={() => setHovered(0)}
              >
                {[1, 2, 3, 4, 5].map((value) => (
                  <button
                    key={value}
                    type="button"
                    role="radio"
                    aria-checked={rating === value}
                    aria-label={`${value} étoile${value > 1 ? "s" : ""}, ${RATING_LABELS[value - 1]}`}
                    onClick={() => {
                      setRating(value);
                      if (error) setError("");
                    }}
                    onMouseEnter={() => setHovered(value)}
                    className="rounded-md p-0.5 outline-none focus-visible:ring-2 focus-visible:ring-[#8B5A2B]/50"
                  >
                    <Star
                      size={30}
                      className={cn(
                        "transition-colors",
                        value <= shown ? "fill-[#E0A526] text-[#E0A526]" : "text-[#D8C8B6]"
                      )}
                    />
                  </button>
                ))}
              </div>
              <span className="text-sm text-[#7A6B5D]">
                {shown ? RATING_LABELS[shown - 1] : "Choisissez une note"}
              </span>
            </div>
          </fieldset>

          <label className="block">
            <span className="mb-2 block text-sm font-semibold text-[#2C2416]">
              Votre commentaire
            </span>
            <textarea
              rows={5}
              value={comment}
              maxLength={MAX_COMMENT}
              onChange={(event) => {
                setComment(event.target.value);
                if (error) setError("");
              }}
              placeholder="L'appartement, l'accueil, le quartier…"
              data-gramm="false"
              data-gramm_editor="false"
              data-enable-grammarly="false"
              data-lt-active="false"
              className="block w-full resize-none rounded-xl border border-[#E3D3C4] bg-white px-4 py-3 text-base leading-6 md:text-sm text-[#2C2416] caret-[#8B5A2B] outline-none transition placeholder:text-[#9A8B7E] focus:border-[#8B5A2B]/60 focus:ring-4 focus:ring-[#8B5A2B]/15"
            />
            <span className="mt-1 block text-right text-xs text-[#9A8B7E]">
              {comment.trim().length} / {MAX_COMMENT}
            </span>
          </label>

          <p className="text-xs leading-5 text-[#7A6B5D]">
            Publié avec votre prénom, l&apos;initiale de votre nom et votre pays.
            {reservation.status === "SEJOUR_PAYE"
              ? " Vous pourrez le modifier jusqu'à la veille de votre départ."
              : " Il ne pourra plus être modifié ensuite."}
          </p>

          {error && <p className="text-xs font-semibold text-[#B5432A]">{error}</p>}

          <ModalActions className="mt-0">
            <ModalButton variant="secondary" disabled={saving} onClick={onClose}>
              Annuler
            </ModalButton>
            <ModalButton disabled={saving} onClick={submit}>
              {saving ? "Envoi…" : reservation.review ? "Enregistrer" : "Publier mon avis"}
            </ModalButton>
          </ModalActions>
        </div>
      )}
    </Modal>
  );
}
