"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import type { SortDirection } from "@/components/dashboard/admin/DataTable";
import type { AdminTableQuery, Paginated } from "@/lib/api";
import { loadWithMemory, recall } from "@/lib/memoryCache";

const DEFAULT_PER_PAGE = 10;

type ServerTableOptions<T> = {
  /** Nom du tableau, pour réafficher aussitôt ses lignes au retour sur la page. */
  name: string;
  /** Appel paginé. Doit être une référence stable (hors composant). */
  fetchPage: (query: AdminTableQuery) => Promise<Paginated<T>>;
  defaultSort: string;
  errorMessage: string;
};

/**
 * Tableau filtré, trié et paginé par le serveur : se branche directement sur
 * `DataTable` (`<DataTable {...table.props} />`). `filters` porte les filtres
 * propres à la page (statut, dates…), remis à zéro avec le reste.
 */
export function useServerTable<T>({
  name,
  fetchPage,
  defaultSort,
  errorMessage
}: ServerTableOptions<T>) {
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(DEFAULT_PER_PAGE);
  const [search, setSearch] = useState("");
  const [sort, setSort] = useState(defaultSort);
  const [direction, setDirection] = useState<SortDirection>("desc");
  const [filters, setFilters] = useState<AdminTableQuery>({});

  const [result, setResult] = useState<Paginated<T> | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const requestId = useRef(0);

  const load = useCallback(async () => {
    // Seule la dernière requête lancée met à jour le tableau.
    const current = ++requestId.current;
    const query: AdminTableQuery = {
      ...filters,
      page,
      per_page: perPage,
      search: search || undefined,
      sort,
      direction
    };
    const key = `${name}:${JSON.stringify(query)}`;
    setLoading(recall(key) === undefined);
    setError(null);
    try {
      await loadWithMemory(
        key,
        () => fetchPage(query),
        (data) => {
          if (current !== requestId.current) return;
          if (
            data.data.length === 0 &&
            data.current_page > 1 &&
            data.last_page < data.current_page
          ) {
            setPage(Math.max(1, data.last_page));
            return;
          }
          setResult(data);
        }
      );
    } catch (err) {
      if (current !== requestId.current) return;
      setResult(null);
      setError(err instanceof Error ? err.message : errorMessage);
    } finally {
      if (current === requestId.current) setLoading(false);
    }
  }, [name, fetchPage, errorMessage, filters, page, perPage, search, sort, direction]);

  useEffect(() => {
    void load();
  }, [load]);

  const setFilter = <K extends keyof AdminTableQuery>(key: K, value: AdminTableQuery[K]) => {
    setFilters((current) => ({ ...current, [key]: value || undefined }));
    setPage(1);
  };

  return {
    filters,
    setFilter,
    props: {
      rows: result?.data ?? [],
      loading,
      error,
      search,
      onSearchChange: (value: string) => {
        setSearch(value);
        setPage(1);
      },
      sort,
      direction,
      onSortChange: (nextSort: string, nextDirection: SortDirection) => {
        setSort(nextSort);
        setDirection(nextDirection);
        setPage(1);
      },
      page: result?.current_page ?? 1,
      lastPage: result?.last_page ?? 1,
      total: result?.total ?? 0,
      from: result?.from ?? null,
      to: result?.to ?? null,
      perPage,
      onPageChange: setPage,
      onPerPageChange: (value: number) => {
        setPerPage(value);
        setPage(1);
      },
      onReset: () => {
        setSearch("");
        setFilters({});
        setSort(defaultSort);
        setDirection("desc");
        setPerPage(DEFAULT_PER_PAGE);
        setPage(1);
      },
      resetLabel: "Réinitialiser les filtres",
      canReset:
        search !== "" ||
        Object.values(filters).some(Boolean) ||
        sort !== defaultSort ||
        direction !== "desc" ||
        perPage !== DEFAULT_PER_PAGE
    }
  };
}
