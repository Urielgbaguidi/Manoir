"use client";

import { Eye, EyeOff, MessageSquareQuote, RotateCcw, Star } from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { AdminPageHeader } from "@/components/dashboard/admin/AdminShell";
import DataTable, {
  FilterField,
  IconAction,
  TableBadge,
  filterInputClass,
  type DataTableColumn,
  type SortDirection
} from "@/components/dashboard/admin/DataTable";
import Modal, { ModalActions, ModalButton } from "@/components/ui/Modal";
import { useToast } from "@/context/ToastContext";
import { api, type AdminTableQuery, type Paginated, type Review } from "@/lib/api";
import { loadWithMemory, recall } from "@/lib/memoryCache";
import { formatDateTime, formatShortDay } from "@/lib/reservationDisplay";

type VisibilityFilter = "all" | "VISIBLE" | "MASQUE";

const DEFAULT_SORT = "created_at";
const DEFAULT_DIRECTION: SortDirection = "desc";
const DEFAULT_PER_PAGE = 10;

const emptyPage: Paginated<Review> = {
  data: [],
  current_page: 1,
  last_page: 1,
  per_page: DEFAULT_PER_PAGE,
  total: 0,
  from: null,
  to: null
};

const apartmentOf = (review: Review) =>
  review.room?.apartment_number
    ? `Appartement N°${review.room.apartment_number}`
    : review.room?.name || "Appartement";

function Stars({ rating }: { rating: number }) {
  return (
    <span className="inline-flex items-center gap-0.5" aria-label={`Note ${rating} sur 5`}>
      {[1, 2, 3, 4, 5].map((value) => (
        <Star
          key={value}
          size={15}
          aria-hidden
          className={value <= rating ? "fill-[#E0A526] text-[#E0A526]" : "text-cream/25"}
        />
      ))}
    </span>
  );
}

/** Modération des avis clients : lecture, masquage et republication. */
export default function AdminReviewsPage() {
  const { showToast } = useToast();
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(DEFAULT_PER_PAGE);
  const [search, setSearch] = useState("");
  const [sort, setSort] = useState(DEFAULT_SORT);
  const [direction, setDirection] = useState<SortDirection>(DEFAULT_DIRECTION);
  const [visibility, setVisibility] = useState<VisibilityFilter>("all");

  const [result, setResult] = useState<Paginated<Review>>(emptyPage);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const requestId = useRef(0);

  const [selected, setSelected] = useState<Review | null>(null);
  const [updatingId, setUpdatingId] = useState<number | null>(null);

  const loadReviews = useCallback(async () => {
    const query: AdminTableQuery = {
      page,
      per_page: perPage,
      search: search || undefined,
      status: visibility === "all" ? undefined : [visibility],
      sort,
      direction
    };

    const current = ++requestId.current;
    const key = `avis:${JSON.stringify(query)}`;
    setLoading(recall(key) === undefined);
    setError(null);
    try {
      await loadWithMemory(
        key,
        () => api.getAdminReviews(query),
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
      setResult(emptyPage);
      setError(err instanceof Error ? err.message : "Impossible de charger les avis.");
    } finally {
      if (current === requestId.current) setLoading(false);
    }
  }, [page, perPage, search, sort, direction, visibility]);

  useEffect(() => {
    loadReviews();
  }, [loadReviews]);

  /** Masque ou republie un avis, sans fenêtre de confirmation (action réversible). */
  const toggleVisibility = async (review: Review) => {
    if (updatingId) return;
    setUpdatingId(review.id);
    try {
      const response = review.hidden_at
        ? await api.publishReview(review.id)
        : await api.hideReview(review.id);
      showToast(response.message, "success");
      setSelected((current) =>
        current?.id === review.id ? { ...current, ...response.review } : current
      );
      loadReviews();
    } catch (err) {
      showToast(err instanceof Error ? err.message : "L'action a échoué.", "error");
    } finally {
      setUpdatingId(null);
    }
  };

  const isFiltered =
    search !== "" ||
    visibility !== "all" ||
    sort !== DEFAULT_SORT ||
    direction !== DEFAULT_DIRECTION ||
    perPage !== DEFAULT_PER_PAGE;

  const resetFilters = () => {
    setSearch("");
    setVisibility("all");
    setSort(DEFAULT_SORT);
    setDirection(DEFAULT_DIRECTION);
    setPerPage(DEFAULT_PER_PAGE);
    setPage(1);
  };

  const columns: DataTableColumn<Review>[] = [
    {
      key: "client",
      header: "Client",
      className: "font-medium text-cream",
      render: (review) => review.user?.name || "Client"
    },
    {
      key: "room",
      header: "Appartement",
      render: (review) => apartmentOf(review)
    },
    {
      key: "rating",
      header: "Note",
      sortKey: "rating",
      render: (review) => <Stars rating={review.rating} />
    },
    {
      key: "comment",
      header: "Commentaire",
      className: "max-w-[320px] whitespace-normal",
      render: (review) => <span className="line-clamp-2">{review.comment}</span>
    },
    {
      key: "status",
      header: "Statut",
      render: (review) =>
        review.hidden_at ? (
          <TableBadge tone="neutral">Masqué</TableBadge>
        ) : (
          <TableBadge tone="success">Publié</TableBadge>
        )
    },
    {
      key: "created_at",
      header: "Donné le",
      sortKey: "created_at",
      render: (review) => formatShortDay(review.created_at)
    },
    {
      key: "actions",
      header: "Actions",
      align: "center",
      render: (review) => (
        <div className="inline-flex items-center gap-2">
          <IconAction label="Lire l'avis" icon={Eye} onClick={() => setSelected(review)} />
          {review.hidden_at ? (
            <IconAction
              label="Republier sur le site"
              icon={RotateCcw}
              tone="success"
              disabled={updatingId !== null}
              onClick={() => toggleVisibility(review)}
            />
          ) : (
            <IconAction
              label="Masquer sur le site"
              icon={EyeOff}
              tone="danger"
              disabled={updatingId !== null}
              onClick={() => toggleVisibility(review)}
            />
          )}
        </div>
      )
    }
  ];

  return (
    <div className="relative text-cream">
      <AdminPageHeader title="Avis clients" />

      <DataTable
        columns={columns}
        rows={result.data}
        rowKey={(review) => review.id}
        loading={loading}
        error={error}
        emptyTitle="Aucun avis"
        emptyMessage="Les avis des clients apparaîtront ici après leurs séjours."
        search={search}
        onSearchChange={(value) => {
          setSearch(value);
          setPage(1);
        }}
        searchPlaceholder="Client, appartement, commentaire…"
        sort={sort}
        direction={direction}
        onSortChange={(nextSort, nextDirection) => {
          setSort(nextSort);
          setDirection(nextDirection);
          setPage(1);
        }}
        page={result.current_page}
        lastPage={result.last_page}
        total={result.total}
        from={result.from}
        to={result.to}
        perPage={perPage}
        onPageChange={setPage}
        onPerPageChange={(value) => {
          setPerPage(value);
          setPage(1);
        }}
        onReset={resetFilters}
        resetLabel="Réinitialiser les filtres"
        canReset={isFiltered}
        filters={
          <FilterField label="Statut">
            <select
              value={visibility}
              onChange={(event) => {
                setVisibility(event.target.value as VisibilityFilter);
                setPage(1);
              }}
              className={filterInputClass}
            >
              <option value="all" className="text-night">
                Tous les avis
              </option>
              <option value="VISIBLE" className="text-night">
                Publiés
              </option>
              <option value="MASQUE" className="text-night">
                Masqués
              </option>
            </select>
          </FilterField>
        }
      />

      <Modal
        open={!!selected}
        onClose={() => setSelected(null)}
        busy={updatingId !== null}
        icon={MessageSquareQuote}
        title={selected ? `Avis de ${selected.user?.name || "un client"}` : undefined}
        description={
          selected
            ? `${apartmentOf(selected)}, séjour du ${formatShortDay(selected.reservation?.check_in)} au ${formatShortDay(selected.reservation?.check_out)}`
            : undefined
        }
        maxWidth="max-w-xl"
      >
        {selected && (
          <div className="space-y-4">
            <div className="flex items-center gap-3">
              <span
                className="inline-flex items-center gap-0.5"
                aria-label={`Note ${selected.rating} sur 5`}
              >
                {[1, 2, 3, 4, 5].map((value) => (
                  <Star
                    key={value}
                    size={20}
                    aria-hidden
                    className={
                      value <= selected.rating ? "fill-[#E0A526] text-[#E0A526]" : "text-[#D8C8B6]"
                    }
                  />
                ))}
              </span>
              <span className="text-sm text-[#7A6B5D]">{selected.rating} sur 5</span>
            </div>
            <p className="whitespace-pre-line rounded-xl border border-[#EADBCD] bg-[#FBF6F1] px-4 py-3 text-sm leading-6 text-[#2C2416]">
              {selected.comment}
            </p>
            <p className="text-xs text-[#7A6B5D]">
              Donné le {formatDateTime(selected.created_at, "—")}
              {selected.hidden_at ? `, masqué le ${formatDateTime(selected.hidden_at, "—")}` : ""}
            </p>
            <ModalActions>
              <ModalButton variant="secondary" onClick={() => setSelected(null)}>
                Fermer
              </ModalButton>
              <ModalButton
                variant={selected.hidden_at ? "success" : "danger"}
                disabled={updatingId !== null}
                onClick={() => toggleVisibility(selected)}
              >
                {selected.hidden_at ? "Republier sur le site" : "Masquer sur le site"}
              </ModalButton>
            </ModalActions>
          </div>
        )}
      </Modal>
    </div>
  );
}
