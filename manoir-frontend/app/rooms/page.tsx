"use client";
export const dynamic = "force-dynamic";
import { Images, Mail, RotateCw } from "lucide-react";
import Image from "next/image";
import Link from "next/link";
import ReviewScore from "@/components/rooms/ReviewScore";
import {
  categoryPrice,
  formatPrice,
  useRoomCategories
} from "@/components/rooms/useRoomCategories";
import { CONTACT_EMAIL, contactMailto } from "@/lib/site";

export default function RoomsPage() {
  const { categories, status, retry } = useRoomCategories();

  return (
    <main className="relative min-h-screen px-4 pb-20 pt-28 text-cream sm:px-6 md:px-10 md:pb-28 md:pt-36">
      <div className="mx-auto max-w-7xl">
        <header className="mb-12 max-w-3xl">
          <h1 className="font-display text-[clamp(2.4rem,6vw,4.75rem)] font-semibold leading-[1.02] tracking-[-0.04em]">
            Nos appartements
          </h1>
          <p className="mt-5 max-w-xl text-lg leading-8 text-cream/75">
            Trois façons de séjourner au Manoir. Choisissez celle qui vous ressemble.
          </p>
        </header>

        {status === "error" || (status === "ready" && categories.length === 0) ? (
          <div role="alert" className="glass-warm max-w-xl rounded-2xl p-8">
            <p className="font-display text-2xl font-semibold">
              Les appartements ne s&apos;affichent pas
            </p>
            <p className="mt-2 text-base leading-7 text-cream/75">
              Nous n&apos;arrivons pas à charger les prix et les photos. Vérifiez votre connexion,
              puis réessayez.
            </p>
            <button
              type="button"
              onClick={retry}
              className="mt-6 inline-flex h-12 items-center gap-2 rounded-full bg-gold px-6 text-[15px] font-semibold text-night transition-colors hover:bg-gold-light"
            >
              <RotateCw size={16} aria-hidden /> Réessayer
            </button>
          </div>
        ) : (
          <div className="grid gap-x-7 gap-y-12 lg:grid-cols-3" aria-busy={status === "loading"}>
            {status === "loading"
              ? [0, 1, 2].map((key) => (
                  <div key={key} aria-hidden>
                    <div className="aspect-[4/3] animate-pulse rounded-2xl bg-white/10" />
                    <div className="mt-5 h-7 w-2/3 animate-pulse rounded bg-white/10" />
                    <div className="mt-3 h-16 animate-pulse rounded bg-white/5" />
                  </div>
                ))
              : categories.map((category, index) => {
                  const price = categoryPrice(category);
                  return (
                    <Link
                      key={category.type}
                      href={`/rooms/${category.slug}`}
                      className="group flex h-full flex-col"
                    >
                      <div className="relative aspect-[4/3] overflow-hidden rounded-2xl bg-night">
                        <Image
                          src={category.images?.[0] || "/assets/rooms/room1.jpg"}
                          alt={`${category.label} du Manoir`}
                          fill
                          sizes="(max-width: 1024px) 100vw, 33vw"
                          className="object-cover"
                          priority={index === 0}
                        />
                        {category.is_blocked && (
                          <span className="absolute left-4 top-4 rounded-full bg-terracotta px-3.5 py-1.5 text-[13px] font-semibold text-white">
                            Indisponible
                          </span>
                        )}
                      </div>
                      <h2 className="mt-5 font-display text-[1.75rem] font-semibold leading-tight tracking-[-0.02em]">
                        {category.label}
                      </h2>
                      <p className="mt-2 text-base leading-7 text-cream/75">
                        {category.short_description}
                      </p>
                      <div className="mt-auto pt-5">
                        <ReviewScore score={category.score} />
                        <div className="mt-5 flex items-end justify-between gap-4">
                          <p className="text-sm text-cream/70">
                            {price.varies ? "Par nuit, à partir de" : "Prix par nuit"}
                            <span className="block whitespace-nowrap font-display text-2xl font-semibold tabular-nums text-cream">
                              {formatPrice(price.from)}
                            </span>
                          </p>
                          <span className="inline-flex h-11 items-center gap-2 whitespace-nowrap rounded-full bg-gold px-5 text-sm font-semibold text-night transition-colors group-hover:bg-gold-light">
                            <Images size={16} aria-hidden />
                            Voir les photos
                          </span>
                        </div>
                      </div>
                    </Link>
                  );
                })}
          </div>
        )}

        <section className="mt-20 grid gap-6 border-t border-gold/20 pt-12 md:mt-28 md:grid-cols-[minmax(0,1fr)_auto] md:items-center">
          <div>
            <h2 className="font-display text-[clamp(1.75rem,3.6vw,2.75rem)] font-semibold leading-tight tracking-[-0.03em]">
              Besoin d&apos;un conseil avant de réserver ?
            </h2>
            <p className="mt-3 text-base leading-7 text-cream/75">
              Écrivez à{" "}
              <a href={`mailto:${CONTACT_EMAIL}`} className="font-semibold underline">
                {CONTACT_EMAIL}
              </a>{" "}
              : l&apos;équipe vous oriente vers le bon appartement.
            </p>
          </div>
          <a
            href={contactMailto("Conseil avant réservation | Le Manoir")}
            className="inline-flex h-12 w-fit items-center justify-center gap-2 whitespace-nowrap rounded-full border border-current px-7 text-[15px] font-semibold transition-colors hover:bg-white/10"
          >
            <Mail size={17} aria-hidden />
            Nous contacter
          </a>
        </section>
      </div>
    </main>
  );
}
