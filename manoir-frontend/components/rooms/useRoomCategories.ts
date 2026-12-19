"use client";

import { useCallback, useEffect, useState } from "react";
import { api, type RoomCategory } from "@/lib/api";

export type CategoriesStatus = "loading" | "ready" | "error";

/**
 * Catégories d'appartements lues en base (prix, textes, photos). Aucun prix de
 * secours : sans réponse du serveur, la page le dit au lieu d'afficher un
 * montant qui pourrait être faux.
 */
export function useRoomCategories() {
  const [categories, setCategories] = useState<RoomCategory[]>([]);
  const [status, setStatus] = useState<CategoriesStatus>("loading");
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;
    setStatus("loading");
    api
      .getRoomCategories()
      .then((results) => {
        if (!active) return;
        setCategories(results);
        setStatus("ready");
      })
      .catch(() => {
        if (active) setStatus("error");
      });
    return () => {
      active = false;
    };
  }, [attempt]);

  const retry = useCallback(() => setAttempt((value) => value + 1), []);

  return { categories, status, retry };
}

/** « 45 000 F », toujours sur une seule ligne. */
export const formatPrice = (value: number) => `${value.toLocaleString("fr-FR")}\u00a0F`;

/** Prix par nuit le plus bas de la catégorie, et s'il varie d'un appartement à l'autre. */
export function categoryPrice(category: RoomCategory): { from: number; varies: boolean } {
  const prices = (category.units ?? [])
    .map((unit) => unit.base_price)
    .filter((price): price is number => typeof price === "number");

  if (category.type !== "vip" || prices.length === 0) {
    return { from: category.price_per_night, varies: false };
  }

  const from = Math.min(...prices);
  return { from, varies: Math.max(...prices) > from };
}
