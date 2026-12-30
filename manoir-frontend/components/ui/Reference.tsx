import type { ReactNode } from "react";
import { cn } from "@/lib/utils";

/**
 * Référence de réservation ou numéro de facture, en chasse fixe : 0 et O, 1 et
 * l se distinguent quand le client la recopie ou la dicte.
 */
export default function Reference({
  children,
  className
}: {
  children: ReactNode;
  className?: string;
}) {
  return <span className={cn("whitespace-nowrap font-mono", className)}>{children}</span>;
}
