"use client";

import { ChevronLeft, ChevronRight, Pencil } from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import ReviewAuthor from "@/components/rooms/ReviewAuthor";
import type { PublicReview } from "@/lib/api";
import { cn } from "@/lib/utils";

/**
 * Avis en cartes qui défilent : au doigt sur téléphone, avec les flèches sur
 * grand écran. Une flèche n'apparaît que s'il reste des avis de son côté.
 */
export default function ReviewCarousel({
  reviews,
  editable,
  onOpen,
  onEdit
}: {
  reviews: PublicReview[];
  /** Avis du client connecté, encore modifiables. */
  editable: ReadonlySet<number>;
  onOpen: (review: PublicReview) => void;
  onEdit: (review: PublicReview) => void;
}) {
  const track = useRef<HTMLUListElement>(null);
  const [more, setMore] = useState({ before: false, after: false });

  const measure = useCallback(() => {
    const list = track.current;
    if (!list) return;
    const before = list.scrollLeft > 4;
    const after = list.scrollLeft + list.clientWidth < list.scrollWidth - 4;
    setMore((current) =>
      current.before === before && current.after === after ? current : { before, after }
    );
  }, []);

  useEffect(() => {
    const list = track.current;
    if (!list) return;
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(list);
    return () => observer.disconnect();
  }, [measure, reviews]);

  const move = (direction: 1 | -1) => {
    const list = track.current;
    if (!list) return;
    const still = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    list.scrollBy({ left: direction * list.clientWidth, behavior: still ? "auto" : "smooth" });
  };

  return (
    <div className="relative">
      <ul
        ref={track}
        onScroll={measure}
        className="flex snap-x items-start snap-mandatory gap-5 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
      >
        {reviews.map((review) => (
          <ReviewCard
            key={review.id}
            review={review}
            onOpen={onOpen}
            onEdit={editable.has(review.id) ? onEdit : undefined}
          />
        ))}
      </ul>
      {more.before && <Arrow side="left" onClick={() => move(-1)} />}
      {more.after && <Arrow side="right" onClick={() => move(1)} />}
    </div>
  );
}

/** Carte à la hauteur de son texte ; « En savoir plus » seulement s'il est coupé. */
function ReviewCard({
  review,
  onOpen,
  onEdit
}: {
  review: PublicReview;
  onOpen: (review: PublicReview) => void;
  /** Absent quand l'avis n'est pas modifiable par ce visiteur. */
  onEdit?: (review: PublicReview) => void;
}) {
  const text = useRef<HTMLParagraphElement>(null);
  const [cut, setCut] = useState(false);

  useEffect(() => {
    const paragraph = text.current;
    if (!paragraph) return;
    const observer = new ResizeObserver(() =>
      setCut(paragraph.scrollHeight > paragraph.clientHeight + 1)
    );
    observer.observe(paragraph);
    return () => observer.disconnect();
  }, [review.comment]);

  return (
    <li className="w-[86%] shrink-0 snap-start rounded-xl border border-[var(--surface-rule)] bg-[var(--surface)] p-5 sm:w-[calc((100%-1.25rem)/2)] lg:w-[calc((100%-2.5rem)/3)]">
      <div className="flex items-start justify-between gap-3">
        <ReviewAuthor review={review} />
        {onEdit && (
          <button
            type="button"
            onClick={() => onEdit(review)}
            aria-label="Modifier mon avis"
            className="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-lg border border-[var(--surface-rule)] px-3 text-sm font-medium text-cream transition-colors hover:border-[var(--surface-rule-hover)]"
          >
            <Pencil size={14} aria-hidden />
            Modifier
          </button>
        )}
      </div>
      <p
        ref={text}
        className="mt-4 line-clamp-5 whitespace-pre-line break-words text-base leading-[1.6] text-cream/90"
      >
        «&nbsp;{review.comment.trim()}&nbsp;»
      </p>
      {cut && (
        <button
          type="button"
          onClick={() => onOpen(review)}
          aria-label={`En savoir plus sur l'avis de ${review.author}`}
          className="-mb-2 inline-flex min-h-11 items-center text-base text-gold underline-offset-4 hover:underline"
        >
          En savoir plus
        </button>
      )}
    </li>
  );
}

function Arrow({ side, onClick }: { side: "left" | "right"; onClick: () => void }) {
  const Icon = side === "left" ? ChevronLeft : ChevronRight;
  return (
    <button
      type="button"
      onClick={onClick}
      aria-label={side === "left" ? "Avis précédents" : "Avis suivants"}
      className={cn(
        "absolute top-1/2 hidden size-11 -translate-y-1/2 place-items-center rounded-full border border-[var(--surface-rule)] bg-[var(--surface)] text-cream shadow-lg transition-colors hover:border-[var(--surface-rule-hover)] md:grid",
        side === "left" ? "-left-5" : "-right-5"
      )}
    >
      <Icon size={20} aria-hidden />
    </button>
  );
}
