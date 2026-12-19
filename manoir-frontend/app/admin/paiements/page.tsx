"use client";

import { Eye } from "lucide-react";
import { useCallback, useState } from "react";
import { AdminPageHeader } from "@/components/dashboard/admin/AdminShell";
import DataTable, {
  FilterField,
  IconAction,
  TableBadge,
  filterInputClass,
  type DataTableColumn
} from "@/components/dashboard/admin/DataTable";
import DateRangeFilter from "@/components/dashboard/admin/DateRangeFilter";
import { useServerTable } from "@/components/dashboard/admin/useServerTable";
import InvoicePreview, {
  adminVoucherPreview,
  type PreviewedInvoice
} from "@/components/reservations/InvoicePreview";
import { api, type AdminPayment, type AdminTableQuery } from "@/lib/api";
import {
  formatCurrency,
  formatDateTime,
  paymentLabel,
  paymentOperatorLabel,
  paymentProviderLabel,
  paymentStatus,
  paymentTypeLabel,
  reservationRef,
  reservationTitle
} from "@/lib/reservationDisplay";

const fetchPage = (query: AdminTableQuery) => api.getAdminPayments(query);

const apartmentOf = ({ reservation }: AdminPayment) =>
  reservation.room?.apartment_number
    ? `Appartement N°${reservation.room.apartment_number}`
    : reservationTitle(reservation);

/** Paiements de tous les clients, en lecture seule. */
export default function AdminPaymentsPage() {
  const { props, filters, setFilter } = useServerTable<AdminPayment>({
    fetchPage,
    defaultSort: "date",
    errorMessage: "Impossible de charger les paiements."
  });
  const [preview, setPreview] = useState<PreviewedInvoice | null>(null);
  const closePreview = useCallback(() => setPreview(null), []);

  const columns: DataTableColumn<AdminPayment>[] = [
    {
      key: "date",
      header: "Date",
      sortKey: "date",
      className: "min-w-[104px] whitespace-normal",
      render: (payment) => formatDateTime(payment.paid_at || payment.created_at, "—")
    },
    {
      key: "client",
      header: "Client",
      render: ({ reservation }) => (
        <div>
          <p className="font-medium text-cream">{reservation.user?.name || "Client inconnu"}</p>
          <p className="text-xs text-cream/50">{reservation.user?.email}</p>
        </div>
      )
    },
    {
      key: "object",
      header: "Objet",
      render: (payment) => (
        <div>
          <p className="text-cream/80">{paymentLabel(payment)}</p>
          <p className="text-xs text-cream/50">
            {apartmentOf(payment)} · {reservationRef(payment.reservation)}
          </p>
        </div>
      )
    },
    {
      key: "method",
      header: "Moyen",
      render: (payment) => (
        <div>
          <p>{paymentTypeLabel(payment)}</p>
          <p className="text-xs text-cream/50">
            {paymentOperatorLabel(payment) ?? paymentProviderLabel(payment)}
          </p>
        </div>
      )
    },
    {
      key: "amount",
      header: "Montant",
      sortKey: "amount",
      className: "whitespace-nowrap font-semibold text-cream",
      render: (payment) => formatCurrency(payment.amount)
    },
    {
      key: "status",
      header: "Statut",
      sortKey: "status",
      render: (payment) => (
        <TableBadge tone={paymentStatus[payment.status].tone}>
          {paymentStatus[payment.status].label}
        </TableBadge>
      )
    },
    {
      key: "invoice",
      header: "Facture",
      align: "center",
      render: ({ voucher, reservation }) =>
        voucher ? (
          <IconAction
            label={`Voir la facture ${voucher.number}`}
            icon={Eye}
            onClick={() => setPreview(adminVoucherPreview(voucher, reservation))}
          />
        ) : (
          "—"
        )
    }
  ];

  return (
    <div className="relative text-cream">
      <AdminPageHeader title="Paiements" />

      <DataTable
        {...props}
        title="Paiements des clients"
        columns={columns}
        rowKey={(payment) => payment.id}
        emptyTitle="Aucun paiement"
        emptyMessage="Aucun paiement ne correspond à votre recherche."
        minWidth="960px"
        searchPlaceholder="Client, réf. (MN121126), facture…"
        filters={
          <>
            <FilterField label="Statut">
              <select
                value={String(filters.status ?? "")}
                onChange={(event) => setFilter("status", event.target.value)}
                className={filterInputClass}
              >
                <option value="" className="text-night">
                  Tous les paiements
                </option>
                {Object.entries(paymentStatus).map(([status, { label }]) => (
                  <option key={status} value={status.toUpperCase()} className="text-night">
                    {label}
                  </option>
                ))}
              </select>
            </FilterField>
            <DateRangeFilter
              label="Paiement du"
              from={filters.date_from}
              to={filters.date_to}
              onFromChange={(value) => setFilter("date_from", value)}
              onToChange={(value) => setFilter("date_to", value)}
            />
          </>
        }
      />

      <InvoicePreview invoice={preview} onClose={closePreview} />
    </div>
  );
}
