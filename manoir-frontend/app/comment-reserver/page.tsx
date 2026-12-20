import Link from "next/link";
import type { ReservationStatus } from "@/lib/api";
import { statusLabels } from "@/lib/reservationDisplay";

const steps = [
  {
    title: "Choisissez l'appartement et vos dates",
    text: "Regardez les photos, les vidéos et le prix par nuit. La disponibilité s'affiche aussitôt."
  },
  {
    title: "Complétez vos informations",
    text: "Connectez-vous ou créez un compte, avec un e-mail confirmé et un numéro de téléphone. Indiquez le nombre de voyageurs."
  },
  {
    title: "Envoyez votre demande",
    text: "C'est gratuit : rien n'est payé à cette étape. L'équipe du Manoir l'étudie et vous prévient par e-mail."
  },
  {
    title: "Payez votre séjour",
    text: "Une fois la demande validée, réglez le séjour complet dans votre espace client, par Mobile Money ou par carte, avant l'heure limite affichée."
  },
  {
    title: "Recevez votre Bon de Séjour",
    text: "Il est prêt à télécharger dès que le paiement est confirmé. Présentez-le à votre arrivée."
  }
];

const questions = [
  {
    question: "Et si je dépasse le délai de paiement ?",
    answer:
      "La demande expire et l'appartement est remis à la location. C'est aussi le cas si la date d'arrivée passe sans paiement. Vous pouvez refaire une demande."
  },
  {
    question: "Puis-je annuler ?",
    answer:
      "Oui. Tant que rien n'est payé, l'annulation est sans frais jusqu'au jour de l'arrivée inclus. Un séjour déjà payé s'annule jusqu'à la veille de l'arrivée : vous indiquez votre motif et l'équipe vous contacte pour la suite."
  },
  {
    question: "Puis-je prolonger mon séjour ?",
    answer:
      "Oui, après au moins une journée sur place et avant votre date de départ. L'équipe valide la demande, vous la réglez en ligne, puis un nouveau Bon de Séjour est émis."
  },
  {
    question: "Comment est calculé le prix ?",
    answer:
      "Nombre de nuits multiplié par le prix par nuit, payé en une fois. Chaque paiement est vérifié auprès du prestataire avant d'être confirmé."
  }
];

// Les libellés sont ceux de l'espace client : le guide ne peut pas en diverger.
const statuses: Array<[ReservationStatus, string]> = [
  ["EN_ATTENTE", "L'équipe du Manoir étudie votre demande. Rien n'est à payer."],
  ["VALIDEE_PAIEMENT_REQUIS", "Votre demande est validée. Payez avant l'heure limite affichée."],
  [
    "PAIEMENT_EN_COURS",
    "Votre paiement est parti. Vos dates restent bloquées en attendant sa confirmation."
  ],
  ["SEJOUR_PAYE", "Votre séjour est confirmé et le Bon de Séjour est disponible."],
  ["REFUSEE", "L'équipe n'a pas pu accepter la demande. Le motif vous est envoyé."],
  ["EXPIREE", "Le délai de paiement ou la date d'arrivée est passé. L'appartement est libéré."],
  ["ANNULEE", "Vous avez annulé avant le début du séjour."],
  ["LIBEREE", "Votre séjour est fini, l'appartement est de nouveau disponible."]
];

const sectionTitle =
  "font-display text-[clamp(2rem,4vw,3.25rem)] font-semibold leading-[1.05] tracking-[-0.03em]";

export default function HowToReservePage() {
  return (
    <main className="relative min-h-screen px-4 pb-24 pt-28 text-cream sm:px-6 md:px-10 md:pb-32 md:pt-36">
      <div className="mx-auto max-w-7xl">
        <header className="grid gap-8 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-end">
          <div>
            <h1 className="max-w-4xl font-display text-[clamp(2.4rem,6vw,4.75rem)] font-semibold leading-[1.02] tracking-[-0.04em]">
              Comment réserver au Manoir
            </h1>
            <p className="mt-5 max-w-xl text-lg leading-8 text-cream/75">
              La demande de réservation est gratuite. Vous ne payez qu&apos;après la validation de
              l&apos;équipe.
            </p>
          </div>
          <Link
            href="/rooms"
            className="inline-flex h-12 w-fit items-center justify-center whitespace-nowrap rounded-full bg-gold px-7 text-[15px] font-semibold text-night transition-colors hover:bg-gold-light"
          >
            Voir les appartements
          </Link>
        </header>

        <section className="mt-16 md:mt-24" aria-labelledby="etapes">
          <h2 id="etapes" className="sr-only">
            Les étapes
          </h2>
          <ol className="border-b border-gold/25">
            {steps.map((step, index) => (
              <li
                key={step.title}
                className="grid gap-x-8 gap-y-2 border-t border-gold/25 py-8 md:grid-cols-[4rem_minmax(0,5fr)_minmax(0,6fr)] md:items-baseline md:py-10"
              >
                <span
                  aria-hidden
                  className="font-display text-4xl font-semibold tabular-nums leading-none text-gold-light"
                >
                  {index + 1}
                </span>
                <h3 className="font-display text-[clamp(1.5rem,2.4vw,2rem)] font-semibold leading-tight tracking-[-0.02em]">
                  {step.title}
                </h3>
                <p className="max-w-[36rem] text-[17px] leading-8 text-cream/75">{step.text}</p>
              </li>
            ))}
          </ol>
        </section>

        <section className="mt-24 grid gap-10 md:mt-36 lg:grid-cols-[minmax(0,4fr)_minmax(0,7fr)]">
          <h2 id="questions" className={`${sectionTitle} scroll-mt-28`}>
            Les questions fréquentes
          </h2>
          <div className="border-b border-gold/25">
            {questions.map((item, index) => (
              <details
                key={item.question}
                open={index === 0}
                className="group border-t border-gold/25"
              >
                <summary className="flex cursor-pointer list-none items-center justify-between gap-6 py-5 font-display text-xl font-semibold [&::-webkit-details-marker]:hidden">
                  {item.question}
                  <span aria-hidden className="text-2xl font-normal leading-none text-gold-light">
                    <span className="group-open:hidden">+</span>
                    <span className="hidden group-open:inline">−</span>
                  </span>
                </summary>
                <p className="max-w-[40rem] pb-6 text-[17px] leading-8 text-cream/75">
                  {item.answer}
                </p>
              </details>
            ))}
          </div>
        </section>

        <section className="mt-24 md:mt-32">
          <h2 className={sectionTitle}>Suivre votre demande</h2>
          <p className="mt-4 max-w-xl text-[17px] leading-8 text-cream/75">
            Votre espace client affiche toujours où vous en êtes.
          </p>
          <dl className="glass-warm mt-8 rounded-2xl px-5 md:px-8">
            {statuses.map(([status, text], index) => (
              <div
                key={status}
                className={`grid gap-1 py-5 md:grid-cols-[16rem_minmax(0,1fr)] md:gap-8 ${index > 0 ? "border-t border-gold/15" : ""}`}
              >
                <dt className="text-base font-semibold">{statusLabels[status]}</dt>
                <dd className="text-base leading-7 text-cream/75">{text}</dd>
              </div>
            ))}
          </dl>
        </section>
      </div>
    </main>
  );
}
