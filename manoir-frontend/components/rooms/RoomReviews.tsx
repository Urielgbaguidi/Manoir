"use client";

import { MessageSquareText } from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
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

/**
 * Avis publiés sur un appartement : note moyenne et commentaires des clients
 * qui y ont séjourné, en cartes. Une fenêtre donne le détail de tous les avis.
 *
 * Le client connecté donne ici son avis dès son arrivée, un par séjour. Tant
 * que le séjour dure, sa carte vient en premier avec un bouton « Modifier ».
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

  // Séjours du client ici dont l'avis peut être donné ou modifié.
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

  // Avis modifiables du client, retrouvés dans les avis publiés.
  const editable = useMemo(
    () => new Set(myStays.flatMap((stay) => (stay.review ? [stay.review.id] : []))),
    [myStays]
  );
  const cards = useMemo(
    () =>
      [...(data?.reviews ?? [])]
        .sort((a, b) => Number(editable.has(b.id)) - Number(editable.has(a.id)))
        .slice(0, CAROUSEL_REVIEWS),
    [data, editable]
  );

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

      {myStays
        .filter((stay) => !stay.review)
        .map((stay) => (
          <div
            key={stay.id}
            className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-[var(--surface-rule)] bg-[var(--surface)] p-5"
          >
            <div className="min-w-0">
              <p className="font-semibold leading-6 text-cream">
                Votre séjour du {formatStayPeriod(stay)}
              </p>
              <p className="text-sm leading-6 text-cream/75">
                Vous n&apos;avez pas encore donné votre avis.
              </p>
            </div>
            <button
              type="button"
              onClick={() => setReviewing(stay)}
              className="inline-flex h-11 shrink-0 items-center justify-center rounded-lg bg-gold px-5 text-sm font-semibold text-night transition hover:brightness-105 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold/60"
            >
              Donner mon avis
            </button>
          </div>
        ))}

      <ReviewModal
        reservation={reviewing}
        onClose={() => setReviewing(null)}
        onSaved={(review, canEdit) => {
          setMyStays((stays) =>
            stays.flatMap((stay) => {
              if (stay.id !== review.reservation_id) return [stay];
              return canEdit ? [{ ...stay, review }] : [];
            })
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
          Aucun avis pour le moment. Les clients de cet appartement peuvent donner le leur ici, dès
          leur arrivée, une fois connectés.
        </p>
      ) : (
        <>
          <ReviewCarousel
            reviews={cards}
            editable={editable}
            onOpen={(review) => openList(review.id)}
            onEdit={(review) =>
              setReviewing(myStays.find((stay) => stay.review?.id === review.id) ?? null)
            }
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
