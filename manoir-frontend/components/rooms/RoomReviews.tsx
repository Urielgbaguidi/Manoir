"use client";

import { MessageSquareText, Star } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import ReviewModal from "@/components/reservations/ReviewModal";
import ReviewCarousel from "@/components/rooms/ReviewCarousel";
import ReviewScore from "@/components/rooms/ReviewScore";
import ReviewsWindow from "@/components/rooms/ReviewsWindow";
import { useAuth } from "@/context/AuthContext";
import {
  api,
  type Reservation,
  type ReviewSummary,
  type RoomReviews as RoomReviewsData
} from "@/lib/api";
import { loadWithMemory, recall } from "@/lib/memoryCache";
import { formatStayPeriod } from "@/lib/reservationDisplay";

/** Avis présentés en cartes ; la fenêtre les montre tous. */
const CAROUSEL_REVIEWS = 12;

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
 * Avis publiés sur un appartement : note moyenne et commentaires des clients
 * qui y ont séjourné, en cartes. Une fenêtre donne le détail de tous les avis.
 *
 * Le client connecté dont un séjour dans cet appartement est terminé donne
 * (ou modifie) ici son avis, un par séjour.
 */
export default function RoomReviews({
  slug,
  onScore
}: {
  slug: string;
  /** Note relue au serveur, pour que le reste de la page l'affiche aussi. */
  onScore?: (score: ReviewSummary) => void;
}) {
  const { user, isAdmin } = useAuth();
  const [data, setData] = useState<RoomReviewsData | null>(() => recall(`avis:${slug}`) ?? null);
  const [failed, setFailed] = useState(false);
  const [reload, setReload] = useState(0);
  const [myStays, setMyStays] = useState<Reservation[]>([]);
  const [reviewing, setReviewing] = useState<Reservation | null>(null);
  const [listOpen, setListOpen] = useState(false);
  const [startAt, setStartAt] = useState<number | null>(null);
  const notifyScore = useRef(onScore);
  notifyScore.current = onScore;

  useEffect(() => {
    let active = true;
    setFailed(false);
    loadWithMemory(
      `avis:${slug}`,
      () => api.getRoomReviews(slug),
      (result, fresh) => {
        if (!active || !fresh) return;
        setData(result);
        notifyScore.current?.({ average: result.average, count: result.count });
      }
    ).catch(() => active && setFailed(true));
    return () => {
      active = false;
    };
  }, [slug, reload]);

  // Nouvel appartement affiché : pas d'avis de l'appartement précédent.
  useEffect(() => {
    setData(recall(`avis:${slug}`) ?? null);
    setListOpen(false);
  }, [slug]);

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

  const openList = (id: number | null) => {
    setStartAt(id);
    setListOpen(true);
  };

  // Un incident de chargement ne doit pas encombrer la page de l'appartement.
  if (failed) return null;

  return (
    <section
      id="avis"
      className="mt-16 scroll-mt-20 space-y-8 border-t border-gold/15 pt-12"
      aria-busy={data === null}
    >
      <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-5">
        <div>
          <h2 className="font-display text-3xl font-semibold tracking-tight text-cream">
            Avis des voyageurs
          </h2>
          <ReviewScore score={data} className="mt-4" />
        </div>
        {data && data.count > 0 && (
          <button
            type="button"
            onClick={() => openList(null)}
            className="inline-flex h-11 items-center justify-center gap-2 rounded-full border border-current px-6 text-sm font-semibold text-cream transition-colors hover:bg-white/10"
          >
            {data.count > 1 ? `Lire les ${data.count} avis` : "Lire l'avis"}
            <MessageSquareText size={16} aria-hidden />
          </button>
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
        <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3" aria-hidden>
          <div className="h-56 rounded-xl bg-white/5 motion-safe:animate-pulse" />
          <div className="hidden h-56 rounded-xl bg-white/5 motion-safe:animate-pulse sm:block" />
          <div className="hidden h-56 rounded-xl bg-white/5 motion-safe:animate-pulse lg:block" />
        </div>
      ) : data.count === 0 ? (
        <p className="max-w-2xl text-base leading-7 text-cream/75">
          Aucun avis pour le moment. Les voyageurs qui ont séjourné dans cet appartement peuvent
          donner leur avis sur cette page, une fois connectés.
        </p>
      ) : (
        <>
          <ReviewCarousel
            reviews={data.reviews.slice(0, CAROUSEL_REVIEWS)}
            onOpen={(review) => openList(review.id)}
          />
          <ReviewsWindow
            open={listOpen}
            data={data}
            startAt={startAt}
            onClose={() => setListOpen(false)}
          />
        </>
      )}
    </section>
  );
}
