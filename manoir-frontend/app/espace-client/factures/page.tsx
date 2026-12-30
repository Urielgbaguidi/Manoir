"use client";

import { Download, Eye, FileText } from "lucide-react";
import { useCallback, useEffect, useMemo, useState } from "react";
import DataTable, {
  IconAction,
  useLocalTable,
  type DataTableColumn
} from "@/components/dashboard/admin/DataTable";
import { ClientPageHeader } from "@/components/dashboard/client/ClientShell";
import InvoicePreview, { type PreviewedInvoice } from "@/components/reservations/InvoicePreview";
import VoucherButton from "@/components/reservations/VoucherButton";
import { useAuth } from "@/context/AuthContext";
import { useToast } from "@/context/ToastContext";
import { api, type Reservation } from "@/lib/api";
import { MY_RESERVATIONS, loadWithMemory, recall } from "@/lib/memoryCache";
import {
  availableDocuments,
  documentHref,
  documentLabels,
  formatCurrency,
  formatShortDay,
  formatStayPeriod,
  reservationRef,
  reservationTitle,
  reservationVouchers,
  voucherLabel
} from "@/lib/reservationDisplay";
import Reference from "@/components/ui/Reference";

type InvoiceRow = {
  key: string;
  label: string;
  number: string | null;
  reservation: Reservation;
  date: string | null;
  amount: number | null;
  load: PreviewedInvoice["load"];
} & ({ kind: "voucher"; voucherId: number } | { kind: "document"; href: string });

function invoiceRows(reservation: Reservation): InvoiceRow[] {
  const vouchers: InvoiceRow[] = reservationVouchers(reservation).map((voucher) => ({
    key: `voucher-${voucher.id}`,
    kind: "voucher",
    voucherId: voucher.id,
    label: voucherLabel(voucher),
    number: voucher.number,
    reservation,
    date: voucher.issued_at,
    amount: voucher.amount,
    load: () => api.downloadVoucherPdf(voucher.id)
  }));

  const documents: InvoiceRow[] = availableDocuments(reservation).map((kind) => ({
    key: `document-${reservation.id}-${kind}`,
    kind: "document",
    href: documentHref(reservation, kind),
    label: documentLabels[kind],
    number:
      kind === "deposit"
        ? (reservation.deposit_invoice_number ?? null)
        : kind === "stay"
          ? (reservation.stay_invoice_number ?? null)
          : null,
    reservation,
    date: kind === "cancellation" ? (reservation.cancelled_at ?? null) : null,
    amount: null,
    load: () => api.downloadReservationDocumentPdf(String(reservation.id), kind)
  }));

  return [...vouchers, ...documents];
}

export default function FacturesPage() {
  const { user } = useAuth();
  const { showToast } = useToast();
  const [reservations, setReservations] = useState<Reservation[]>(
    () => recall(MY_RESERVATIONS) ?? []
  );
  const [loading, setLoading] = useState(() => recall(MY_RESERVATIONS) === undefined);
  const [preview, setPreview] = useState<PreviewedInvoice | null>(null);
  const closePreview = useCallback(() => setPreview(null), []);

  useEffect(() => {
    if (!user) return;
    loadWithMemory(MY_RESERVATIONS, () => api.getMyReservations(), setReservations)
      .catch(() => showToast("Impossible de charger vos factures.", "error"))
      .finally(() => setLoading(false));
  }, [user, showToast]);

  const data = useMemo(() => reservations.flatMap(invoiceRows), [reservations]);

  const table = useLocalTable(data, {
    initialSort: "date",
    initialDirection: "desc",
    searchText: (row) =>
      [
        row.label,
        row.number ?? "",
        reservationTitle(row.reservation),
        reservationRef(row.reservation),
        formatStayPeriod(row.reservation),
        row.date ? formatShortDay(row.date) : ""
      ].join(" "),
    sortValue: (row, key) => {
      if (key === "date") return row.date ? new Date(row.date).getTime() : null;
      if (key === "amount") return row.amount;
      if (key === "document") return row.label;
      return null;
    }
  });

  const columns: DataTableColumn<InvoiceRow>[] = [
    {
      key: "document",
      header: "Document",
      sortKey: "document",
      render: (row) => (
        <div className="flex items-center gap-3">
          <span className="flex shrink-0 text-cream/50">
            <FileText size={16} />
          </span>
          <div>
            <p className="font-medium text-cream">{row.label}</p>
            {row.number && (
              <p className="text-xs text-cream/50">
                N° <Reference>{row.number}</Reference>
              </p>
            )}
          </div>
        </div>
      )
    },
    {
      key: "reservation",
      header: "Séjour",
      render: ({ reservation }) => (
        <div>
          <p className="text-cream/80">{reservationTitle(reservation)}</p>
          <p className="text-xs text-cream/50">{formatStayPeriod(reservation)}</p>
        </div>
      )
    },
    {
      key: "date",
      header: "Émis le",
      sortKey: "date",
      render: (row) => (row.date ? formatShortDay(row.date) : "—")
    },
    {
      key: "amount",
      header: "Montant",
      sortKey: "amount",
      render: (row) =>
        row.amount != null ? (
          <span className="font-semibold text-cream">{formatCurrency(row.amount)}</span>
        ) : (
          "—"
        )
    },
    {
      key: "actions",
      header: "Actions",
      align: "center",
      render: (row) => (
        <div className="inline-flex items-center gap-2">
          <IconAction
            label={`Voir ${row.label}`}
            icon={Eye}
            onClick={() =>
              setPreview({
                title: row.number ? `${row.label} ${row.number}` : row.label,
                description: `${reservationTitle(row.reservation)}, ${formatStayPeriod(row.reservation)}`,
                load: row.load
              })
            }
          />
          {row.kind === "voucher" ? (
            <VoucherButton
              voucherId={row.voucherId}
              label={`Télécharger ${row.label}`}
              variant="icon"
            />
          ) : (
            <IconAction
              label={`Télécharger ${row.label}`}
              icon={Download}
              tone="success"
              href={row.href}
            />
          )}
        </div>
      )
    }
  ];

  return (
    <div>
      <ClientPageHeader
        title="Factures"
        description="Vos Bons de Séjour et documents, à consulter ou télécharger à tout moment."
      />

      <DataTable
        {...table}
        title="Mes factures"
        columns={columns}
        rowKey={(row) => row.key}
        loading={loading}
        searchPlaceholder="Rechercher un document…"
        emptyTitle={data.length ? "Aucun résultat" : "Aucune facture pour l'instant"}
        emptyMessage={
          data.length
            ? "Modifiez votre recherche pour trouver ce que vous cherchez."
            : "Votre Bon de Séjour apparaît dès que le paiement de votre séjour est confirmé."
        }
      />

      <InvoicePreview invoice={preview} onClose={closePreview} />
    </div>
  );
}
