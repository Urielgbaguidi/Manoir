"use client";

import { MessageSquareQuote, Star } from "lucide-react";
import { useEffect, useState } from "react";
import ReviewModal from "@/components/reservations/ReviewModal";
import { useAuth } from "@/context/AuthContext";
import { api, type Reservation, type RoomReviews as RoomReviewsData } from "@/lib/api";
import { loadWithMemory, recall } from "@/lib/memoryCache";
import { formatStayPeriod } from "@/lib/reservationDisplay";

const monthYear = (iso: string | null) =>
  iso
    ? new Date(`${iso.slice(0, 10)}T00:00:00`).toLocaleDateString("fr-FR", {
        month: "long",
        year: "numeric"
      })
    : null;

function Stars({ rating, size = 15 }: { rating: number; size?: number }) {
  return (
    <span className="flex items-center gap-0.5" aria-label={`Note ${rating} sur 5`}>
      {[1, 2, 3, 4, 5].map((value) => (
        <Star
          key={value}
          size={size}
          aria-hidden
          className={
            value <= Math.round(rating) ? "fill-gold-light text-gold-light" : "text-cream/20"
          }
        />
      ))}
    </span>
  );
}

/**
 * Avis publiés sur un appartement : note moyenne et commentaires des
 * clients qui y ont séjourné (prénom et initiale du nom).
 *
 * Le client connecté dont un séjour dans cet appartement est terminé donne
 * (ou modifie) ici son avis, un par séjour.
 */
export default function RoomReviews({ slug }: { slug: string }) {
  const { user, isAdmin } = useAuth();
  const [data, setData] = useState<RoomReviewsData | null>(() => recall(`avis:${slug}`) ?? null);
  const [failed, setFailed] = useState(false);
  const [reload, setReload] = useState(0);
  const [myStays, setMyStays] = useState<Reservation[]>([]);
  const [reviewing, setReviewing] = useState<Reservation | null>(null);

  useEffect(() => {
    let active = true;
    setFailed(false);
    loadWithMemory(
      `avis:${slug}`,
      () => api.getRoomReviews(slug),
      (result, fresh) => {
        if (active && fresh) setData(result);
      }
    ).catch(() => active && setFailed(true));
    return () => {
      active = false;
    };
  }, [slug, reload]);

  // Nouvel appartement affiché : pas d'avis de l'appartement précédent.
  useEffect(() => setData(recall(`avis:${slug}`) ?? null), [slug]);

  // Séjours terminés du client dans cet appartement.
  const userId = user?.id;
  useEffect(() => {
    setMyStays([]);
    if (!userId || isAdmin) return;
    let active = true;
    api
      .getMyReservations()
      .then(
        (reservations) =>
          active && setMyStays(reservations.filter((r) => r.can_review && r.room?.slug === slug))
      )
      .catch(() => undefined);
    return () => {
      active = false;
    };
  }, [slug, userId, isAdmin]);

  // Un incident de chargement ne doit pas encombrer la page de l'appartement.
  if (failed) return null;

  return (
    <section className="space-y-4" aria-busy={data === null}>
      <div className="flex flex-wrap items-center justify-between gap-4">
        <h2 className="flex items-center gap-2 font-display text-xl font-bold text-cream">
          <MessageSquareQuote size={20} />
          Avis des voyageurs
        </h2>
        {data && data.count > 0 && (
          <div className="flex items-center gap-3">
            <Stars rating={data.average} size={17} />
            <span className="text-sm text-cream/70">
              <strong className="font-semibold text-cream">
                {data.average.toLocaleString("fr-FR", { minimumFractionDigits: 1 })}
              </strong>{" "}
              sur 5, {data.count} avis
            </span>
          </div>
        )}
      </div>

      {myStays.map((stay) => (
        <div
          key={stay.id}
          className="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-gold/25 bg-gold/[0.06] p-5"
        >
          <div className="min-w-0">
            <p className="text-xs text-gold/70">Votre séjour du {formatStayPeriod(stay)}</p>
            {stay.review ? (
              <div className="mt-2 flex items-center gap-2 text-sm text-cream/75">
                <Stars rating={stay.review.rating} />
                <span>Merci pour votre avis.</span>
              </div>
            ) : (
              <p className="mt-1 text-sm leading-6 text-cream/75">
                Comment s&apos;est passé votre séjour ? Votre avis aide les prochains voyageurs.
              </p>
            )}
          </div>
          <button
            type="button"
            onClick={() => setReviewing(stay)}
            className="inline-flex shrink-0 items-center justify-center gap-2 rounded-xl bg-gold px-5 py-2.5 text-xs font-semibold text-night transition hover:brightness-105 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold/60"
          >
            <Star size={14} />
            {stay.review ? "Modifier mon avis" : "Donner mon avis"}
          </button>
        </div>
      ))}

      <ReviewModal
        reservation={reviewing}
        onClose={() => setReviewing(null)}
        onSaved={(review) => {
          setMyStays((stays) =>
            stays.map((stay) => (stay.id === review.reservation_id ? { ...stay, review } : stay))
          );
          setReviewing(null);
          setReload((value) => value + 1);
        }}
      />

      {data === null ? (
        <div className="h-24 animate-pulse rounded-2xl bg-white/5" />
      ) : data.count === 0 ? (
        <div className="rounded-2xl border border-dashed border-gold/20 bg-white/5 p-8 text-[15px] leading-6 text-cream/70">
          Aucun avis pour le moment. Les voyageurs qui ont séjourné dans cet appartement peuvent
          donner leur avis sur cette page, une fois connectés.
        </div>
      ) : (
        <ul className="space-y-3">
          {data.reviews.map((review) => (
            <li key={review.id} className="rounded-2xl border border-gold/15 bg-white/5 p-5">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="font-semibold text-cream">{review.author}</p>
                <Stars rating={review.rating} />
              </div>
              {monthYear(review.stayed_on) && (
                <p className="mt-0.5 text-xs text-cream/50">
                  Séjour en {monthYear(review.stayed_on)}
                </p>
              )}
              <p className="mt-3 whitespace-pre-line text-[15px] leading-7 text-cream/80">
                {review.comment}
              </p>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
