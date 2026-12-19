"use client";

import { AnimatePresence, motion } from "framer-motion";
import {
  BedDouble,
  CalendarRange,
  ChevronDown,
  KeyRound,
  LayoutDashboard,
  LogOut,
  Receipt,
  UserRound,
  Wallet,
  type LucideIcon
} from "lucide-react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useRef, useState } from "react";
import { useAuth } from "@/context/AuthContext";
import type { User } from "@/lib/api";
import { isAdminUser } from "@/lib/roles";
import { initialsOf } from "@/lib/site";
import { cn } from "@/lib/utils";

type AccountLink = { label: string; href: string; icon: LucideIcon };

const clientLinks: AccountLink[] = [
  { label: "Mon espace", href: "/espace-client", icon: LayoutDashboard },
  { label: "Mes réservations", href: "/espace-client/reservations", icon: CalendarRange },
  { label: "Mes factures", href: "/espace-client/factures", icon: Receipt },
  { label: "Mon profil", href: "/espace-client/profil", icon: UserRound }
];

const adminLinks: AccountLink[] = [
  { label: "Administration", href: "/admin", icon: LayoutDashboard },
  { label: "Réservations", href: "/admin/reservations", icon: CalendarRange },
  { label: "Paiements", href: "/admin/paiements", icon: Wallet },
  { label: "Appartements", href: "/admin/rooms", icon: BedDouble },
  { label: "Sécurité du compte", href: "/admin/securite", icon: KeyRound }
];

const rowClass =
  "flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-[15px] transition-colors hover:bg-white/5";

/**
 * Nom, e-mail, raccourcis du compte et déconnexion. Le premier raccourci,
 * l'espace du compte, est mis en avant.
 */
export function AccountPanel({ user, onNavigate }: { user: User; onNavigate: () => void }) {
  const { logout } = useAuth();
  const links = isAdminUser(user) ? adminLinks : clientLinks;

  return (
    <>
      <div className="px-3 pb-3 pt-2">
        <p className="truncate text-base font-semibold text-cream">{user.name}</p>
        <p className="truncate text-sm text-cream/70">{user.email}</p>
      </div>
      <ul className="border-y border-gold/15 py-2">
        {links.map((link, index) => (
          <li key={link.href}>
            <Link
              href={link.href}
              onClick={onNavigate}
              className={cn(
                rowClass,
                index === 0 ? "font-semibold text-gold-light" : "text-cream/85 hover:text-cream"
              )}
            >
              <link.icon size={18} aria-hidden className="shrink-0" />
              {link.label}
            </Link>
          </li>
        ))}
      </ul>
      <div className="pt-2">
        <button
          type="button"
          onClick={() => {
            onNavigate();
            logout();
          }}
          className={cn(rowClass, "account-logout font-medium")}
        >
          <LogOut size={18} aria-hidden className="shrink-0" />
          Se déconnecter
        </button>
      </div>
    </>
  );
}

/** Menu du compte de la barre de navigation (ordinateur). */
export default function AccountMenu({ user, onDark }: { user: User; onDark: boolean }) {
  const [open, setOpen] = useState(false);
  const containerRef = useRef<HTMLDivElement>(null);
  const triggerRef = useRef<HTMLButtonElement>(null);
  const pathname = usePathname();

  useEffect(() => setOpen(false), [pathname]);

  useEffect(() => {
    if (!open) return;
    const onPointerDown = (event: PointerEvent) => {
      if (!containerRef.current?.contains(event.target as Node)) setOpen(false);
    };
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key !== "Escape") return;
      setOpen(false);
      triggerRef.current?.focus();
    };
    document.addEventListener("pointerdown", onPointerDown);
    document.addEventListener("keydown", onKeyDown);
    return () => {
      document.removeEventListener("pointerdown", onPointerDown);
      document.removeEventListener("keydown", onKeyDown);
    };
  }, [open]);

  return (
    <div
      ref={containerRef}
      className="relative hidden lg:block"
      onBlur={(event) => {
        // La tabulation sort du menu : on le referme.
        if (event.relatedTarget && !event.currentTarget.contains(event.relatedTarget)) {
          setOpen(false);
        }
      }}
    >
      <div className={cn(onDark && "on-dark")}>
        <button
          ref={triggerRef}
          type="button"
          onClick={() => setOpen((value) => !value)}
          aria-expanded={open}
          aria-controls="account-menu"
          aria-label={`Mon compte, ${user.name}`}
          className="flex h-10 items-center gap-2 rounded-full border border-gold/25 bg-white/5 pl-1 pr-3 text-cream transition-colors hover:border-gold/60 hover:bg-gold/15 aria-expanded:border-gold"
        >
          <span className="grid size-8 shrink-0 place-items-center rounded-full bg-gold text-[13px] font-semibold text-night">
            {initialsOf(user.name)}
          </span>
          <span className="hidden max-w-24 truncate text-[15px] font-medium xl:block">
            {user.name.split(" ")[0]}
          </span>
          <ChevronDown
            size={16}
            aria-hidden
            className={cn("shrink-0 transition-transform", open && "rotate-180")}
          />
        </button>
      </div>

      <AnimatePresence>
        {open && (
          <motion.div
            id="account-menu"
            initial={{ opacity: 0, y: -6 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0, y: -6 }}
            transition={{ duration: 0.16 }}
            className="admin-panel absolute right-0 top-[calc(100%+18px)] z-[100] w-72 rounded-2xl border border-gold/20 p-2 shadow-xl"
          >
            <AccountPanel user={user} onNavigate={() => setOpen(false)} />
          </motion.div>
        )}
      </AnimatePresence>
    </div>
  );
}
