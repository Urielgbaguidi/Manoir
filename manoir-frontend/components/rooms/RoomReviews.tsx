"use client";

import { MessageSquareQuote, Star } from "lucide-react";
import { useEffect, useState } from "react";
import { api, type RoomReviews as RoomReviewsData } from "@/lib/api";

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
 */
export default function RoomReviews({ slug }: { slug: string }) {
  const [data, setData] = useState<RoomReviewsData | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let active = true;
    setData(null);
    setFailed(false);
    api
      .getRoomReviews(slug)
      .then((result) => active && setData(result))
      .catch(() => active && setFailed(true));
    return () => {
      active = false;
    };
  }, [slug]);

  // Un incident de chargement ne doit pas encombrer la page de l'appartement.
  if (failed) return null;

  return (
    <section className="space-y-4" aria-busy={data === null}>
      <div className="flex flex-wrap items-center justify-between gap-4">
        <h2 className="flex items-center gap-2 font-display text-xl font-bold uppercase tracking-wider text-cream">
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

      {data === null ? (
        <div className="h-24 animate-pulse rounded-2xl bg-white/5" />
      ) : data.count === 0 ? (
        <div className="rounded-2xl border border-dashed border-gold/20 bg-white/5 p-8 text-[15px] leading-6 text-cream/70">
          Aucun avis pour le moment. Les voyageurs qui séjournent dans cet appartement peuvent
          donner leur avis depuis leur espace client.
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
                <p className="mt-0.5 text-xs text-cream/50">Séjour en {monthYear(review.stayed_on)}</p>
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
