"use client";

import { Mail, MapPin, Phone } from "lucide-react";
import Image from "next/image";
import Link from "next/link";
import { useAuth } from "@/context/AuthContext";
import { isAdminUser } from "@/lib/roles";
import { ROOM_CATEGORIES } from "@/lib/roomCategories";
import {
  CONTACT_ADDRESS,
  CONTACT_EMAIL,
  CONTACT_PHONE,
  contactMailto,
  contactMapUrl,
  contactTel
} from "@/lib/site";

type FooterLink = { label: string; href: string };

const linkClass =
  "inline-block py-1.5 text-cream/80 underline decoration-transparent underline-offset-4 transition-colors hover:text-cream hover:decoration-current";

const apartmentLinks: FooterLink[] = [
  ...ROOM_CATEGORIES.map((category) => ({
    label: category.label.replace("Appartement ", ""),
    href: `/rooms/${category.slug}`
  })),
  { label: "Voir tout", href: "/rooms" }
];

const bookingLinks: FooterLink[] = [
  { label: "Réserver un séjour", href: "/rooms" },
  { label: "Comment réserver", href: "/comment-reserver" },
  { label: "Questions fréquentes", href: "/comment-reserver#questions" }
];

export default function Footer() {
  const year = new Date().getFullYear();
  const { user } = useAuth();

  const accountLinks: FooterLink[] = !user
    ? [
        { label: "Se connecter", href: "/auth/login" },
        { label: "Créer un compte", href: "/auth/register" }
      ]
    : isAdminUser(user)
      ? [{ label: "Back-office", href: "/admin" }]
      : [
          { label: "Mon espace", href: "/espace-client" },
          { label: "Mes réservations", href: "/espace-client/reservations" },
          { label: "Mes factures", href: "/espace-client/factures" }
        ];

  const contacts = [
    { icon: MapPin, label: CONTACT_ADDRESS, href: contactMapUrl(), external: true },
    { icon: Phone, label: CONTACT_PHONE, href: contactTel() },
    { icon: Mail, label: CONTACT_EMAIL, href: contactMailto() }
  ];

  return (
    <footer id="contact" className="on-dark bg-night-800 text-cream">
      <div className="px-4 sm:px-6 md:px-10">
        <div className="mx-auto grid max-w-7xl grid-cols-2 gap-x-8 gap-y-12 py-14 md:grid-cols-3 md:py-20 lg:grid-cols-[minmax(0,1.7fr)_repeat(3,minmax(0,1fr))_minmax(0,1.4fr)]">
          <div className="col-span-2 md:col-span-3 lg:col-span-1">
            <Link href="/" className="inline-flex items-center gap-3">
              <Image
                src="/assets/logo.jpg"
                alt=""
                width={56}
                height={56}
                className="size-14 shrink-0 rounded-full bg-cream object-cover"
              />
              <span className="font-display text-2xl font-semibold tracking-[-0.02em]">
                Le Manoir
              </span>
            </Link>
            <p className="mt-5 max-w-xs text-[15px] leading-7 text-cream/75">
              Maison d&apos;hôtes à Cotonou. Un lieu façonné par des mains, porté par des cœurs.
            </p>
          </div>

          <FooterColumn title="Appartements" links={apartmentLinks} />
          <FooterColumn title="Réservation" links={bookingLinks} />
          <FooterColumn title="Compte" links={accountLinks} />

          <div className="col-span-2 sm:col-span-1 md:col-span-3 lg:col-span-1">
            <h2 className="text-base font-semibold">Contact</h2>
            <address className="mt-4 not-italic">
              <ul className="space-y-1 text-[15px]">
                {contacts.map((item) => (
                  <li key={item.label}>
                    <a
                      href={item.href}
                      {...(item.external ? { target: "_blank", rel: "noopener noreferrer" } : {})}
                      className="inline-flex items-start gap-3 py-1.5 text-cream/80 underline decoration-transparent underline-offset-4 transition-colors hover:text-cream hover:decoration-current"
                    >
                      <item.icon
                        size={17}
                        aria-hidden
                        className="mt-0.5 shrink-0 text-gold-light"
                      />
                      <span className="min-w-0 break-words">{item.label}</span>
                    </a>
                  </li>
                ))}
              </ul>
            </address>
          </div>
        </div>
      </div>

      {/* Le trait occupe toute la largeur de l'écran, le texte reste aligné sur les colonnes. */}
      <div className="border-t border-gold/20 px-4 sm:px-6 md:px-10">
        <p className="mx-auto max-w-7xl py-7 text-sm text-cream/70">
          © {year} Le Manoir. Tous droits réservés.
        </p>
      </div>
    </footer>
  );
}

function FooterColumn({ title, links }: { title: string; links: FooterLink[] }) {
  return (
    <nav aria-label={title}>
      <h2 className="text-base font-semibold">{title}</h2>
      <ul className="mt-4 space-y-1 text-[15px]">
        {links.map((link) => (
          <li key={link.label}>
            <Link href={link.href} className={linkClass}>
              {link.label}
            </Link>
          </li>
        ))}
      </ul>
    </nav>
  );
}
