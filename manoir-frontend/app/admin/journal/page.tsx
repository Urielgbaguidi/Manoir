"use client";

import { Eye, History } from "lucide-react";
import { useState } from "react";
import { AdminPageHeader } from "@/components/dashboard/admin/AdminShell";
import DataTable, {
  FilterField,
  IconAction,
  TableBadge,
  filterInputClass,
  type BadgeTone,
  type DataTableColumn
} from "@/components/dashboard/admin/DataTable";
import DateRangeFilter from "@/components/dashboard/admin/DateRangeFilter";
import { useServerTable } from "@/components/dashboard/admin/useServerTable";
import Modal, { ModalActions, ModalButton } from "@/components/ui/Modal";
import NotFoundView from "@/components/ui/NotFoundView";
import Reference from "@/components/ui/Reference";
import { useAuth } from "@/context/AuthContext";
import { activityFieldLabel, activityTypeLabels, activityValue } from "@/lib/activityDisplay";
import { api, type ActivityEntry, type ActivityEvent, type AdminTableQuery } from "@/lib/api";
import { formatDateTime } from "@/lib/reservationDisplay";

const fetchPage = (query: AdminTableQuery) => api.getAdminActivities(query);

const events: Record<ActivityEvent, { label: string; tone: BadgeTone }> = {
  created: { label: "Création", tone: "success" },
  updated: { label: "Modification", tone: "warning" },
  deleted: { label: "Suppression", tone: "error" }
};

const authorName = (entry: ActivityEntry) => entry.author?.name || "Automatique";

function Subject({ entry }: { entry: ActivityEntry }) {
  return /^MN\d{6}$/.test(entry.subject) ? (
    <Reference>{entry.subject}</Reference>
  ) : (
    <>{entry.subject}</>
  );
}

/** Journal d'activité, en lecture seule : réservé au super administrateur. */
export default function ActivityJournalPage() {
  const { user } = useAuth();
  if (!user?.is_super_admin) return <NotFoundView />;
  return <ActivityJournal />;
}

function ActivityJournal() {
  const { props, filters, setFilter } = useServerTable<ActivityEntry>({
    name: "journal",
    fetchPage,
    defaultSort: "created_at",
    errorMessage: "Impossible de charger le journal."
  });
  const [selected, setSelected] = useState<ActivityEntry | null>(null);

  const columns: DataTableColumn<ActivityEntry>[] = [
    {
      key: "created_at",
      header: "Date",
      sortKey: "created_at",
      className: "whitespace-nowrap",
      render: (entry) => formatDateTime(entry.created_at, "—")
    },
    {
      key: "author",
      header: "Fait par",
      render: (entry) => (
        <div>
          <p className="font-medium text-cream">{authorName(entry)}</p>
          {entry.author && (
            <p className="text-xs text-cream/50">
              {entry.author.is_admin ? "Administrateur" : "Client"}
            </p>
          )}
        </div>
      )
    },
    {
      key: "event",
      header: "Action",
      render: (entry) => (
        <TableBadge tone={events[entry.event].tone}>{events[entry.event].label}</TableBadge>
      )
    },
    {
      key: "subject",
      header: "Élément",
      render: (entry) => (
        <div>
          <p className="text-cream/80">{entry.type ? activityTypeLabels[entry.type] : "—"}</p>
          <p className="text-xs text-cream/50">
            <Subject entry={entry} />
          </p>
        </div>
      )
    },
    {
      key: "changes",
      header: "Champs concernés",
      className: "max-w-[300px] whitespace-normal",
      render: (entry) => (
        <span className="line-clamp-2">
          {entry.changes.map(({ field }) => activityFieldLabel(field)).join(", ") || "—"}
        </span>
      )
    },
    {
      key: "actions",
      header: "Détail",
      align: "center",
      render: (entry) => (
        <IconAction label="Voir le détail" icon={Eye} onClick={() => setSelected(entry)} />
      )
    }
  ];

  return (
    <div className="relative text-cream">
      <AdminPageHeader title="Journal d'activité" />

      <DataTable
        {...props}
        columns={columns}
        rowKey={(entry) => entry.id}
        emptyTitle="Aucune activité"
        emptyMessage="Les créations, modifications et suppressions apparaîtront ici."
        minWidth="900px"
        searchPlaceholder="Nom ou e-mail de l'auteur…"
        filters={
          <>
            <FilterField label="Élément">
              <select
                value={String(filters.status ?? "")}
                onChange={(event) => setFilter("status", event.target.value)}
                className={filterInputClass}
              >
                <option value="" className="text-night">
                  Tous les éléments
                </option>
                {Object.entries(activityTypeLabels).map(([type, label]) => (
                  <option key={type} value={type} className="text-night">
                    {label}
                  </option>
                ))}
              </select>
            </FilterField>
            <DateRangeFilter
              label="Du"
              from={filters.date_from}
              to={filters.date_to}
              onFromChange={(value) => setFilter("date_from", value)}
              onToChange={(value) => setFilter("date_to", value)}
            />
          </>
        }
      />

      <Modal
        open={!!selected}
        onClose={() => setSelected(null)}
        icon={History}
        title={
          selected
            ? `${selected.type ? activityTypeLabels[selected.type] : "Élément"} ${selected.subject}`
            : undefined
        }
        description={
          selected
            ? `${events[selected.event].label} ${selected.author ? `par ${selected.author.name}` : "automatique"}, le ${formatDateTime(selected.created_at, "—")}`
            : undefined
        }
        maxWidth="max-w-xl"
      >
        {selected && (
          <div className="space-y-4">
            <dl className="max-h-[55vh] divide-y divide-[#EADBCD] overflow-y-auto rounded-xl border border-[#EADBCD] bg-[#FBF6F1] px-4 text-sm text-[#2C2416]">
              {selected.changes.map(({ field, old, new: next }) => (
                <div key={field} className="py-3">
                  <dt className="text-xs text-[#7A6B5D]">{activityFieldLabel(field)}</dt>
                  <dd className="mt-1 whitespace-pre-line break-words font-semibold">
                    {selected.event === "updated" && old !== null && old !== "" && (
                      <span className="block font-normal text-[#7A6B5D] line-through">
                        {activityValue(field, old, selected.type)}
                      </span>
                    )}
                    {activityValue(field, selected.event === "deleted" ? old : next, selected.type)}
                  </dd>
                </div>
              ))}
            </dl>
            <ModalActions>
              <ModalButton variant="secondary" onClick={() => setSelected(null)}>
                Fermer
              </ModalButton>
            </ModalActions>
          </div>
        )}
      </Modal>
    </div>
  );
}
