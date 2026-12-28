"use client";

import { ArrowRight, BookOpen, CalendarDays, KeyRound, Mail, Wallet } from "lucide-react";
import Image from "next/image";
import Link from "next/link";
import LogoSeal from "@/components/ui/LogoSeal";
import Reveal from "@/components/ui/Reveal";
import ReviewScore from "@/components/rooms/ReviewScore";
import {
  categoryPrice,
  formatPrice,
  useRoomCategories
} from "@/components/rooms/useRoomCategories";
import type { RoomCategory } from "@/lib/api";
import { ROOM_CATEGORIES } from "@/lib/roomCategories";
import { contactMailto } from "@/lib/site";
import Testimonials from "./Testimonials";

const primaryButton =
  "inline-flex h-12 items-center justify-center gap-2 whitespace-nowrap rounded-full bg-gold px-7 text-[15px] font-semibold text-night transition-colors hover:bg-gold-light";
const secondaryButton =
  "inline-flex h-12 items-center justify-center gap-2 whitespace-nowrap rounded-full border border-current px-7 text-[15px] font-semibold text-cream transition-colors hover:bg-white/10";
const sectionTitle =
  "font-display text-[clamp(2rem,4.4vw,3.5rem)] font-semibold leading-[1.05] tracking-[-0.03em]";

const bookingSteps = [
  {
    icon: CalendarDays,
    title: "Envoyez votre demande",
    text: "Choisissez l'appartement et vos dates. C'est gratuit et sans engagement."
  },
  {
    icon: Wallet,
    title: "Payez après validation",
    text: "Dès que l'équipe accepte, vous réglez en ligne, par Mobile Money ou par carte."
  },
  {
    icon: KeyRound,
    title: "Arrivez",
    text: "Votre Bon de Séjour est prêt à télécharger. Présentez-le à votre arrivée."
  }
];

export default function LeManoirHome() {
  const { categories } = useRoomCategories();

  return (
    <main className="relative text-cream">
      <section
        id="home"
        className="on-dark relative flex min-h-[100svh] flex-col justify-end overflow-hidden px-4 pb-12 pt-28 sm:px-6 md:px-10 md:pb-16"
      >
        <Image
          src="/assets/hero-accueil.png"
          alt="Chambre du Manoir : lit en bois massif et suspensions allumées"
          fill
          priority
          sizes="100vw"
          className="object-cover"
        />
        <div className="absolute inset-0 bg-gradient-to-t from-night via-night/45 to-night/35" />
        {/* Le menu reste lisible devant les lampes de la photo. */}
        <div className="absolute inset-x-0 top-0 h-40 bg-gradient-to-b from-night/80 to-transparent" />

        <div className="absolute right-6 top-28 z-10 hidden sm:block md:right-12 md:top-32">
          <LogoSeal sizeClassName="size-20 md:size-28" />
        </div>

        <div className="relative mx-auto w-full max-w-7xl">
          <h1 className="font-display text-[clamp(4rem,12vw,11rem)] font-semibold leading-none tracking-[-0.05em]">
            Le Manoir
          </h1>
          <div className="mt-6 grid gap-7 md:mt-8 md:grid-cols-[minmax(0,1fr)_auto] md:items-end">
            <p className="max-w-md text-lg leading-7 text-cream/90">
              Une parenthèse enchantée au cœur de Cotonou. Que le temps vous y soit doux.
            </p>
            <div className="flex flex-col gap-3 sm:flex-row">
              <Link href="/rooms" className={primaryButton}>
                Réserver un séjour
              </Link>
              <Link href="/comment-reserver" className={secondaryButton}>
                Comment réserver ?
              </Link>
            </div>
          </div>
        </div>
      </section>

      <section id="suites" className="px-4 py-20 sm:px-6 md:px-10 md:py-28">
        <div className="mx-auto max-w-7xl">
          <Reveal className="mb-10 flex flex-col gap-4 md:mb-14 md:flex-row md:items-end md:justify-between">
            <h2 className={sectionTitle}>Nos appartements</h2>
            <Link href="/rooms" className={`${secondaryButton} group w-fit`}>
              Voir tous les appartements
              <ArrowRight
                size={18}
                aria-hidden
                className="transition-transform motion-safe:group-hover:translate-x-1"
              />
            </Link>
          </Reveal>

          <div className="grid gap-6 md:grid-cols-2 lg:grid-cols-3 lg:gap-8">
            {ROOM_CATEGORIES.map((base) => (
              <ApartmentCard
                key={base.type}
                base={base}
                category={categories.find((item) => item.type === base.type)}
              />
            ))}
          </div>
        </div>
      </section>

      <section className="border-y border-gold/15 bg-[var(--surface)]">
        <div className="grid md:grid-cols-2">
          <div className="relative min-h-[22rem] md:min-h-[42rem]">
            <Image
              src="/assets/hero_detail.jpg"
              alt="Chambre d'un appartement du Manoir, lumière chaude et tapis tissés"
              fill
              sizes="(max-width: 768px) 100vw, 50vw"
              className="object-cover"
            />
          </div>
          <Reveal className="flex max-w-[40rem] flex-col justify-center px-4 py-16 sm:px-6 md:px-14 md:py-24 lg:px-20">
            <h2 className={sectionTitle}>Un sanctuaire de calme</h2>
            <p className="mt-6 text-[17px] leading-8 text-cream/80">
              Chaque appartement a été imaginé comme un havre de paix. Bois, pierre, lin et coton
              s&apos;y mêlent, avec une bibliothèque botanique et une sélection musicale soignée.
            </p>
            <p className="mt-4 text-[17px] leading-8 text-cream/80">
              Voyage d&apos;affaires ou escapade à deux, vous avez les clés et votre autonomie.
            </p>
          </Reveal>
        </div>
      </section>

      <section id="decouvrir" className="px-4 py-20 sm:px-6 md:px-10 md:py-32">
        <div className="mx-auto max-w-7xl">
          <Reveal>
            <h2 className={sectionTitle}>Votre séjour commence ici</h2>
          </Reveal>
          <ol className="mt-12 grid gap-6 md:grid-cols-3 lg:gap-8">
            {bookingSteps.map((step, index) => (
              <li
                key={step.title}
                className="rounded-2xl border border-[var(--surface-rule)] bg-[var(--surface)] p-6 lg:p-8"
              >
                <span className="grid size-14 place-items-center rounded-xl bg-gold text-night">
                  <step.icon size={26} strokeWidth={1.75} aria-hidden />
                </span>
                <h3 className="mt-6 font-display text-2xl font-semibold tracking-[-0.02em]">
                  {index + 1}. {step.title}
                </h3>
                <p className="mt-3 text-base leading-7 text-cream/75">{step.text}</p>
              </li>
            ))}
          </ol>
          <div className="mt-10 flex flex-col gap-3 sm:flex-row">
            <Link href="/comment-reserver" className={primaryButton}>
              Lire le guide complet
              <BookOpen size={18} aria-hidden />
            </Link>
          </div>
        </div>
      </section>

      <Testimonials />

      <section className="px-4 pb-24 pt-20 sm:px-6 md:px-10 md:pb-36 md:pt-32">
        <div className="mx-auto grid max-w-7xl gap-8 md:grid-cols-2 md:items-end">
          <Reveal>
            <h2 className="font-display text-[clamp(2.6rem,6.6vw,5.5rem)] font-semibold leading-none tracking-[-0.04em]">
              L&apos;art de recevoir
            </h2>
          </Reveal>
          <div>
            <p className="max-w-[34rem] text-[17px] leading-8 text-cream/80">
              Ici, on vous reçoit comme à la maison : un appartement tout équipé, avec cuisine
              privée, dans un quartier calme et sécurisé. Vous posez vos valises, et vous profitez.
            </p>
            <div className="mt-7 flex flex-col gap-3 sm:flex-row sm:flex-wrap">
              <Link href="/rooms" className={primaryButton}>
                Voir nos appartements
              </Link>
              <a href={contactMailto()} className={secondaryButton}>
                <Mail size={17} aria-hidden /> Nous contacter
              </a>
            </div>
          </div>
        </div>
      </section>
    </main>
  );
}

/**
 * Carte d'une catégorie d'appartements. Le nom, l'adresse, la photo et la
 * description sont connus d'avance ; le texte de la base remplace la
 * description et le prix s'ajoute dès que l'API répond.
 */
function ApartmentCard({
  base,
  category
}: {
  base: (typeof ROOM_CATEGORIES)[number];
  category?: RoomCategory;
}) {
  const price = category ? categoryPrice(category) : null;

  return (
    <Link
      href={`/rooms/${base.slug}`}
      className="group flex flex-col overflow-hidden rounded-2xl border border-[var(--surface-rule)] bg-[var(--surface)] transition-[transform,border-color,box-shadow] duration-300 ease-out hover:border-[var(--surface-rule-hover)] hover:shadow-[0_18px_40px_-24px_rgb(0_0_0/0.45)] motion-safe:hover:-translate-y-1 md:max-lg:last:col-span-2 md:max-lg:last:flex-row"
    >
      <div className="relative aspect-[4/3] overflow-hidden bg-night md:max-lg:group-last:w-1/2">
        <Image
          src={base.image}
          alt={`${base.label} du Manoir`}
          fill
          sizes="(max-width: 768px) 100vw, (max-width: 1024px) 50vw, 33vw"
          className="object-cover transition-transform duration-500 ease-out motion-safe:group-hover:scale-[1.04]"
        />
      </div>
      <div className="flex flex-1 flex-col p-6">
        <h3 className="font-display text-2xl font-semibold tracking-[-0.02em]">
          {category?.label ?? base.label}
        </h3>
        <p className="mt-2 min-h-[5.25rem] text-base leading-7 text-cream/75">
          {category?.short_description || base.description}
        </p>
        <div className="mt-auto pt-5">
          <ReviewScore score={category?.score} />
          <div className="mt-5 flex min-h-14 flex-wrap items-end justify-between gap-x-4 gap-y-3">
            {price && (
              <p className="text-sm text-cream/75">
                {price.varies ? "Par nuit, à partir de" : "Prix par nuit"}
                <span className="block whitespace-nowrap font-display text-2xl font-semibold tabular-nums text-cream">
                  {formatPrice(price.from)}
                </span>
              </p>
            )}
            <span className="ml-auto inline-flex h-11 items-center whitespace-nowrap rounded-full bg-gold px-5 text-sm font-semibold text-night transition-colors group-hover:bg-gold-light">
              Découvrir
            </span>
          </div>
        </div>
      </div>
    </Link>
  );
}
