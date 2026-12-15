"use client";

import type { InputHTMLAttributes } from "react";

export const MIN_GUESTS = 1;
/** Même maximum que l'API (`booking.max_guests`), qui revérifie la valeur. */
export const MAX_GUESTS = 10;

/** Nombre de voyageurs saisi, ou `null` s'il n'est pas un entier de 1 à 10. */
export const parseGuests = (value: string): number | null => {
  const count = /^\d+$/.test(value) ? Number(value) : NaN;
  return count >= MIN_GUESTS && count <= MAX_GUESTS ? count : null;
};

/**
 * Nombre de voyageurs, de 1 à 10. La valeur reste un texte pendant la saisie
 * (le champ peut être vidé) et revient dans les limites en quittant le champ.
 */
export default function GuestsInput({
  value,
  onChange,
  ...props
}: Omit<InputHTMLAttributes<HTMLInputElement>, "value" | "onChange" | "type"> & {
  value: string;
  onChange: (value: string) => void;
}) {
  return (
    <input
      {...props}
      type="number"
      inputMode="numeric"
      min={MIN_GUESTS}
      max={MAX_GUESTS}
      step={1}
      required
      value={value}
      onChange={(event) => onChange(event.target.value)}
      onBlur={() => {
        const count = Math.trunc(Number(value));
        onChange(
          String(Math.min(MAX_GUESTS, Math.max(MIN_GUESTS, Number.isFinite(count) ? count : 1)))
        );
      }}
    />
  );
}
