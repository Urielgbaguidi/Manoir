import type { ReviewSummary } from "@/lib/api";
import { formatRating, ratingLabel } from "@/lib/reviews";
import { cn } from "@/lib/utils";

/** Pastille de note, toujours « sur 5 » pour ne pas être lue sur 10. */
export function RatingBadge({ rating, large = false }: { rating: number; large?: boolean }) {
  return (
    <span
      role="img"
      aria-label={`Note ${formatRating(rating)} sur 5`}
      className={cn(
        "inline-flex shrink-0 items-baseline justify-center whitespace-nowrap rounded-lg rounded-bl-none bg-terracotta font-display font-semibold tabular-nums text-white",
        large ? "px-4 py-3 text-3xl leading-none" : "px-2 py-1.5 text-base leading-none"
      )}
    >
      {formatRating(rating)}
      <span className={large ? "text-base" : "text-xs"}>/5</span>
    </span>
  );
}

/**
 * Note d'un appartement ou d'une catégorie : pastille, mot et nombre d'avis.
 * Rien ne s'affiche tant qu'aucun voyageur n'a donné son avis.
 */
export default function ReviewScore({
  score,
  large = false,
  className
}: {
  score?: ReviewSummary | null;
  large?: boolean;
  className?: string;
}) {
  if (!score || score.count === 0) return null;

  return (
    <span className={cn("flex items-center", large ? "gap-4" : "gap-2.5", className)}>
      <RatingBadge rating={score.average} large={large} />
      <span className="min-w-0">
        <span
          className={cn(
            "block font-semibold text-cream",
            large ? "font-display text-2xl leading-8" : "text-[15px] leading-5"
          )}
        >
          {ratingLabel(score.average)}
        </span>
        <span className={cn("block text-cream/75", large ? "text-sm" : "text-[13px] leading-5")}>
          {score.count} avis
        </span>
      </span>
    </span>
  );
}
