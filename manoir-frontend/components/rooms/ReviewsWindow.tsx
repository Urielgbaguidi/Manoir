"use client";

import { useEffect, useMemo, useState } from "react";
import ReviewAuthor from "@/components/rooms/ReviewAuthor";
import ReviewScore, { RatingBadge } from "@/components/rooms/ReviewScore";
import Modal from "@/components/ui/Modal";
import type { PublicReview, RoomReviews } from "@/lib/api";
import { ratingLabel } from "@/lib/reviews";

type ReviewSort = "recent" | "best" | "worst";

const monthYear = (iso: string) =>
  new Date(`${iso.slice(0, 10)}T00:00:00`).toLocaleDateString("fr-FR", {
    month: "long",
    year: "numeric"
  });

const fullDate = (iso: string) =>
  new Date(iso).toLocaleDateString("fr-FR", { day: "numeric", month: "long", year: "numeric" });

/** Tous les avis d'un appartement : répartition des notes, tri et textes entiers. */
export default function ReviewsWindow({
  open,
  data,
  startAt,
  onClose
}: {
  open: boolean;
  data: RoomReviews;
  /** Avis sur lequel s'ouvre la fenêtre ; le début sinon. */
  startAt: number | null;
  onClose: () => void;
}) {
  return (
    <Modal open={open} onClose={onClose} title="Avis des voyageurs" maxWidth="max-w-3xl">
      <ReviewsContent data={data} startAt={startAt} />
    </Modal>
  );
}

const itemId = (id: number) => `avis-${id}`;

function ReviewsContent({ data, startAt }: { data: RoomReviews; startAt: number | null }) {
  const [sort, setSort] = useState<ReviewSort>("recent");

  // Le serveur envoie les avis du plus récent au plus ancien ; le tri est stable.
  const sorted = useMemo(() => {
    if (sort === "recent") return data.reviews;
    return [...data.reviews].sort((a, b) =>
      sort === "best" ? b.rating - a.rating : a.rating - b.rating
    );
  }, [data, sort]);

  useEffect(() => {
    if (startAt === null) return;
    const item = document.getElementById(itemId(startAt));
    item?.scrollIntoView({ block: "start" });
    item?.focus({ preventScroll: true });
  }, [startAt]);

  return (
    <div className="space-y-6">
      <div className="grid items-center gap-x-10 gap-y-6 sm:grid-cols-[auto_minmax(0,1fr)]">
        <ReviewScore score={data} large />
        <dl className="space-y-2 text-sm">
          {data.distribution.map(({ rating, count }) => (
            <div
              key={rating}
              className="grid grid-cols-[6.5rem_minmax(0,1fr)_1.75rem] items-center gap-3"
            >
              <dt className="text-cream/80">{ratingLabel(rating)}</dt>
              <dd className="contents">
                <span aria-hidden className="h-2 overflow-hidden rounded-full bg-white/10">
                  <span
                    className="block h-full rounded-full bg-terracotta-light"
                    style={{ width: `${(count / data.count) * 100}%` }}
                  />
                </span>
                <span className="text-right font-semibold tabular-nums text-cream">{count}</span>
              </dd>
            </div>
          ))}
        </dl>
      </div>

      {data.reviews.length > 3 && (
        <label className="flex flex-wrap items-center gap-3 text-sm text-cream/80">
          Trier les avis
          <select
            value={sort}
            onChange={(event) => setSort(event.target.value as ReviewSort)}
            className="glass-input h-11 rounded-lg px-3 text-sm"
          >
            <option value="recent">Les plus récents</option>
            <option value="best">Les meilleures notes</option>
            <option value="worst">Les notes les plus basses</option>
          </select>
        </label>
      )}

      <ul className="divide-y divide-[var(--surface-rule)] border-t border-[var(--surface-rule)]">
        {sorted.map((review) => (
          <ReviewItem key={review.id} review={review} />
        ))}
      </ul>

      {data.count > data.reviews.length && (
        <p className="text-sm text-cream/75">
          Les {data.reviews.length} avis les plus récents sont affichés, sur {data.count}.
        </p>
      )}
    </div>
  );
}

function ReviewItem({ review }: { review: PublicReview }) {
  return (
    <li id={itemId(review.id)} tabIndex={-1} className="scroll-mt-10 py-6">
      <div className="flex items-start justify-between gap-4">
        <ReviewAuthor review={review} />
        <RatingBadge rating={review.rating} />
      </div>
      <p className="mt-4 whitespace-pre-line break-words text-base leading-7 text-cream/90">
        «&nbsp;{review.comment.trim()}&nbsp;»
      </p>
      <p className="mt-3 text-[13px] leading-5 text-cream/75">
        {review.stayed_on && <>Séjour en {monthYear(review.stayed_on)}. </>}
        {review.created_at && <>Avis publié le {fullDate(review.created_at)}.</>}
      </p>
    </li>
  );
}
