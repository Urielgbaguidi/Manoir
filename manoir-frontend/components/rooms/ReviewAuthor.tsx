import CountryFlag from "@/components/ui/CountryFlag";
import type { PublicReview } from "@/lib/api";

const countryNames = new Intl.DisplayNames(["fr"], { type: "region" });

/** Auteur d'un avis : initiale, prénom et pays. */
export default function ReviewAuthor({ review }: { review: PublicReview }) {
  return (
    <div className="flex items-center gap-3">
      <span
        aria-hidden
        className="grid size-11 shrink-0 place-items-center rounded-full bg-olive text-lg font-semibold text-white"
      >
        {review.author.charAt(0)}
      </span>
      <div className="min-w-0">
        <p className="break-words font-semibold leading-6 text-cream">{review.author}</p>
        {review.country && (
          <p className="flex items-center gap-1.5 text-sm leading-5 text-cream/75">
            <CountryFlag code={review.country} className="h-3 w-[18px] rounded-[2px]" />
            {countryNames.of(review.country)}
          </p>
        )}
      </div>
    </div>
  );
}
