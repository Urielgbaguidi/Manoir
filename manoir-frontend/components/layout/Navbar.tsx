"use client";

import { AnimatePresence, motion } from "framer-motion";
import { Menu, X } from "lucide-react";
import Image from "next/image";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useState } from "react";
import AccountMenu, { AccountPanel } from "@/components/layout/AccountMenu";
import { useAuth } from "@/context/AuthContext";
import { CONTACT_ADDRESS } from "@/lib/site";
import { cn } from "@/lib/utils";
import ThemeToggle from "@/components/ui/ThemeToggle";
import NotificationBell from "@/components/ui/NotificationBell";

export default function Navbar() {
  const [open, setOpen] = useState(false);
  const [scrolled, setScrolled] = useState(false);
  const { user } = useAuth();
  const pathname = usePathname();
  // Au repos, la navbar "fusionne" avec le fond (transparente) dans les deux
  // thèmes. Sur la home elle surplombe le hero sombre → texte clair (on-dark).
  const onDark = pathname === "/" && !scrolled;

  useEffect(() => {
    document.body.style.overflow = open ? "hidden" : "";
    return () => {
      document.body.style.overflow = "";
    };
  }, [open]);

  useEffect(() => {
    // Hystérésis : évite que l'état bascule en boucle autour d'un seuil unique
    // (sur mobile, la barre d'adresse qui apparaît/disparaît fait osciller scrollY
    // → le fond de la navbar clignotait). Zone morte 10–56px.
    const onScroll = () =>
      setScrolled((prev) => (prev ? window.scrollY > 10 : window.scrollY > 56));
    onScroll();
    window.addEventListener("scroll", onScroll, { passive: true });
    return () => window.removeEventListener("scroll", onScroll);
  }, []);

  const navLinks = [
    { label: "Accueil", href: "/" },
    { label: "Nos appartements", href: "/rooms" },
    { label: "Comment réserver", href: "/comment-reserver" }
  ];

  // Connecté, l'espace du compte se trouve dans le menu du compte.
  if (!user) {
    navLinks.push(
      { label: "Connexion", href: "/auth/login" },
      { label: "S'inscrire", href: "/auth/register" }
    );
  }

  return (
    <>
      <motion.header
        initial={{ y: -90 }}
        animate={{ y: 0 }}
        transition={{ duration: 0.9, ease: [0.22, 1, 0.36, 1] }}
        className="fixed inset-x-0 top-0 z-[90] px-4 pt-3 max-[389px]:px-2 md:px-6 md:pt-4"
      >
        <nav
          className={cn(
            "relative mx-auto flex max-w-7xl items-center justify-between gap-3 rounded-full px-3 py-2.5 transition-colors max-[389px]:gap-2 duration-200 md:px-4",
            scrolled ? "glass-warm" : "border border-transparent bg-transparent"
          )}
        >
          {/* Extrême gauche : sceau + titre */}
          {/* on-dark est posé élément par élément : les panneaux qui s'ouvrent
              (notifications, compte) gardent ainsi les couleurs du thème. */}
          <Link href="/" className={cn("flex items-center gap-3", onDark && "on-dark")}>
            <span className="relative grid size-10 place-items-center overflow-hidden rounded-full border border-gold/30 bg-cream shadow-inner md:size-11">
              <Image
                src="/assets/logo.jpg"
                alt="Le Manoir"
                width={44}
                height={44}
                className="size-full object-cover"
              />
            </span>
            <span className="hidden whitespace-nowrap font-display text-[15px] font-semibold uppercase tracking-[0.3em] text-cream sm:inline md:text-base md:tracking-[0.34em]">
              Le Manoir
            </span>
          </Link>

          {/* Centre : liens de navigation */}
          <div
            className={cn(
              "hidden items-center gap-6 lg:flex xl:absolute xl:left-1/2 xl:-translate-x-1/2 xl:gap-7",
              onDark && "on-dark"
            )}
          >
            {navLinks.map((link) => (
              <Link
                key={link.href}
                href={link.href}
                aria-current={pathname === link.href ? "page" : undefined}
                className="whitespace-nowrap text-[15px] font-medium text-cream/80 underline decoration-transparent decoration-2 underline-offset-8 transition-colors hover:text-cream aria-[current=page]:text-cream aria-[current=page]:decoration-gold"
              >
                {link.label}
              </Link>
            ))}
          </div>

          {/* Extrême droite : Réserver + actions */}
          <div className="flex items-center gap-2.5 max-[389px]:gap-1.5">
            <Link
              href="/rooms"
              className="inline-flex h-10 items-center whitespace-nowrap rounded-full bg-gold px-5 text-[15px] font-semibold text-night transition-colors hover:bg-gold-light max-[389px]:px-3.5"
            >
              Réserver
            </Link>

            {user && <NotificationBell onDark={onDark} />}

            <div className={cn(onDark && "on-dark")}>
              <ThemeToggle />
            </div>

            {user && <AccountMenu user={user} onDark={onDark} />}

            {/* Hamburger — mobile / tablette uniquement */}
            <div className={cn("lg:hidden", onDark && "on-dark")}>
              <button
                type="button"
                aria-label={open ? "Fermer le menu" : "Ouvrir le menu"}
                aria-expanded={open}
                onClick={() => setOpen((current) => !current)}
                className="grid size-10 place-items-center rounded-full border border-gold/25 bg-white/5 text-cream transition hover:border-gold/60 hover:bg-gold/15"
              >
                {open ? <X size={19} /> : <Menu size={19} />}
              </button>
            </div>
          </div>
        </nav>
      </motion.header>

      <AnimatePresence>
        {open ? (
          <motion.div
            key="menu"
            initial={{ clipPath: "inset(0 0 100% 0)" }}
            animate={{ clipPath: "inset(0 0 0% 0)" }}
            exit={{ clipPath: "inset(0 0 100% 0)" }}
            transition={{ duration: 0.35, ease: [0.22, 1, 0.36, 1] }}
            className="on-dark fixed inset-0 z-[100] overflow-y-auto overscroll-contain bg-night text-cream"
          >
            <div className="relative mx-auto flex min-h-screen max-w-7xl flex-col justify-between px-6 pb-10 pt-8 md:px-10 md:pb-14">
              <div className="mb-6 flex items-center justify-between">
                <span className="font-display text-lg font-semibold">Menu</span>
                <button
                  type="button"
                  aria-label="Fermer le menu"
                  onClick={() => setOpen(false)}
                  className="grid size-11 place-items-center rounded-full border border-gold/30 text-cream transition hover:border-gold hover:bg-gold/10"
                >
                  <X size={20} />
                </button>
              </div>

              <motion.div
                initial="hidden"
                animate="visible"
                exit="hidden"
                variants={{
                  hidden: {},
                  visible: { transition: { staggerChildren: 0.04, delayChildren: 0.05 } }
                }}
                className="space-y-1"
              >
                {navLinks.map((link) => (
                  <motion.div
                    key={link.href}
                    variants={{
                      hidden: { y: 16, opacity: 0 },
                      visible: {
                        y: 0,
                        opacity: 1,
                        transition: { duration: 0.35, ease: [0.22, 1, 0.36, 1] }
                      }
                    }}
                  >
                    <Link
                      href={link.href}
                      onClick={() => setOpen(false)}
                      className="flex items-center border-b border-cream/10 py-3 font-display text-[clamp(1.75rem,6vw,3rem)] leading-[1.05] tracking-[-0.02em] text-cream transition-colors hover:text-gold-light"
                    >
                      {link.label}
                    </Link>
                  </motion.div>
                ))}

                {user && (
                  <motion.div
                    variants={{
                      hidden: { y: 16, opacity: 0 },
                      visible: {
                        y: 0,
                        opacity: 1,
                        transition: { duration: 0.35, ease: [0.22, 1, 0.36, 1] }
                      }
                    }}
                  >
                    <div className="-mx-3 pt-5">
                      <AccountPanel user={user} onNavigate={() => setOpen(false)} />
                    </div>
                  </motion.div>
                )}
              </motion.div>

              <div className="mt-8 flex flex-col gap-2 text-[15px] text-cream/75 md:flex-row md:justify-between">
                <span>Maison d&apos;hôtes à Cotonou</span>
                <span>{CONTACT_ADDRESS}</span>
              </div>
            </div>
          </motion.div>
        ) : null}
      </AnimatePresence>
    </>
  );
}
