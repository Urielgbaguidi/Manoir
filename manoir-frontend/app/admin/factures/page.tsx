"use client";

import { Eye, FileText } from "lucide-react";
import { useCallback, useState } from "react";
import { AdminPageHeader } from "@/components/dashboard/admin/AdminShell";
import DataTable, {
  IconAction,
  type DataTableColumn
} from "@/components/dashboard/admin/DataTable";
import DateRangeFilter from "@/components/dashboard/admin/DateRangeFilter";
import { useServerTable } from "@/components/dashboard/admin/useServerTable";
import InvoicePreview, {
  adminVoucherPreview,
  type PreviewedInvoice
} from "@/components/reservations/InvoicePreview";
import VoucherButton from "@/components/reservations/VoucherButton";
import { api, type AdminTableQuery, type AdminVoucher } from "@/lib/api";
import {
  formatCurrency,
  formatDateTime,
  formatStayPeriod,
  reservationRef,
  reservationTitle,
  voucherLabel
} from "@/lib/reservationDisplay";
import Reference from "@/components/ui/Reference";

const fetchPage = (query: AdminTableQuery) => api.getAdminVouchers(query);

/** Factures (Bons de Séjour) de tous les clients : aperçu et téléchargement. */
export default function AdminInvoicesPage() {
  const { props, filters, setFilter } = useServerTable<AdminVoucher>({
    name: "factures",
    fetchPage,
    defaultSort: "issued_at",
    errorMessage: "Impossible de charger les factures."
  });
  const [preview, setPreview] = useState<PreviewedInvoice | null>(null);
  const closePreview = useCallback(() => setPreview(null), []);

  const columns: DataTableColumn<AdminVoucher>[] = [
    {
      key: "number",
      header: "Facture",
      sortKey: "number",
      render: (voucher) => (
        <div className="flex items-center gap-3">
          <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-gold/15 text-gold-light">
            <FileText size={16} />
          </span>
          <div>
            <p className="font-medium text-cream">
              <Reference>{voucher.number}</Reference>
            </p>
            <p className="text-xs text-cream/50">{voucherLabel(voucher)}</p>
          </div>
        </div>
      )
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
      key: "stay",
      header: "Séjour",
      render: ({ reservation }) => (
        <div>
          <p className="text-cream/80">{reservationTitle(reservation)}</p>
          <p className="text-xs text-cream/50">
            {formatStayPeriod(reservation)} · <Reference>{reservationRef(reservation)}</Reference>
          </p>
        </div>
      )
    },
    {
      key: "issued_at",
      header: "Émise le",
      sortKey: "issued_at",
      className: "min-w-[104px] whitespace-normal",
      render: (voucher) => formatDateTime(voucher.issued_at, "—")
    },
    {
      key: "amount",
      header: "Montant",
      sortKey: "amount",
      className: "whitespace-nowrap font-semibold text-cream",
      render: (voucher) => formatCurrency(voucher.amount)
    },
    {
      key: "actions",
      header: "Actions",
      align: "center",
      render: (voucher) => (
        <div className="inline-flex items-center gap-2">
          <IconAction
            label={`Voir la facture ${voucher.number}`}
            icon={Eye}
            onClick={() => setPreview(adminVoucherPreview(voucher, voucher.reservation))}
          />
          <VoucherButton
            admin
            voucherId={voucher.id}
            label={`Télécharger la facture ${voucher.number}`}
            variant="icon"
          />
        </div>
      )
    }
  ];

  return (
    <div className="relative text-cream">
      <AdminPageHeader title="Factures" />

      <DataTable
        {...props}
        title="Factures des clients"
        columns={columns}
        rowKey={(voucher) => voucher.id}
        emptyTitle="Aucune facture"
        emptyMessage="Aucune facture ne correspond à votre recherche."
        minWidth="940px"
        searchPlaceholder="N° de facture, client, réf. (MN121126)…"
        filters={
          <DateRangeFilter
            label="Émise du"
            from={filters.date_from}
            to={filters.date_to}
            onFromChange={(value) => setFilter("date_from", value)}
            onToChange={(value) => setFilter("date_to", value)}
          />
        }
      />

      <InvoicePreview invoice={preview} onClose={closePreview} />
    </div>
  );
}
