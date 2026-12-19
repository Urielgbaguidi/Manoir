"use client";

import { useEffect, useMemo, useState } from "react";
import DataTable, {
  TableBadge,
  useLocalTable,
  type DataTableColumn
} from "@/components/dashboard/admin/DataTable";
import { ClientPageHeader } from "@/components/dashboard/client/ClientShell";
import { useAuth } from "@/context/AuthContext";
import { useToast } from "@/context/ToastContext";
import { api, type Payment, type Reservation } from "@/lib/api";
import {
  formatCurrency,
  formatShortDay,
  paymentLabel,
  paymentOperatorLabel,
  paymentStatus,
  paymentTypeLabel,
  reservationRef,
  reservationTitle
} from "@/lib/reservationDisplay";

type PaymentRow = { payment: Payment; reservation: Reservation };

const paymentDate = (payment: Payment) => payment.paid_at || payment.created_at;

export default function PaiementsPage() {
  const { user } = useAuth();
  const { showToast } = useToast();
  const [reservations, setReservations] = useState<Reservation[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    if (!user) return;
    api
      .getMyReservations()
      .then(setReservations)
      .catch(() => showToast("Impossible de charger vos paiements.", "error"))
      .finally(() => setLoading(false));
  }, [user, showToast]);

  const data = useMemo<PaymentRow[]>(
    () =>
      reservations.flatMap((reservation) =>
        (reservation.payments || []).map((payment) => ({ payment, reservation }))
      ),
    [reservations]
  );

  const table = useLocalTable(data, {
    initialSort: "date",
    initialDirection: "desc",
    searchText: ({ payment, reservation }) =>
      [
        paymentLabel(payment),
        reservationTitle(reservation),
        paymentTypeLabel(payment),
        paymentOperatorLabel(payment) ?? "",
        paymentStatus[payment.status].label,
        formatShortDay(paymentDate(payment)),
        String(payment.amount),
        reservationRef(reservation)
      ].join(" "),
    sortValue: ({ payment }, key) => {
      if (key === "date") return new Date(paymentDate(payment)).getTime();
      if (key === "amount") return payment.amount;
      if (key === "method") return paymentTypeLabel(payment);
      if (key === "status") return paymentStatus[payment.status].label;
      return null;
    }
  });

  const columns: DataTableColumn<PaymentRow>[] = [
    {
      key: "date",
      header: "Date",
      sortKey: "date",
      render: ({ payment }) => formatShortDay(paymentDate(payment))
    },
    {
      key: "object",
      header: "Objet",
      render: ({ payment, reservation }) => (
        <div>
          <p className="font-medium text-cream">{paymentLabel(payment)}</p>
          <p className="text-xs text-cream/50">
            {reservationTitle(reservation)} · {reservationRef(reservation)}
          </p>
        </div>
      )
    },
    {
      key: "method",
      header: "Moyen de paiement",
      sortKey: "method",
      render: ({ payment }) => (
        <div>
          <p>{paymentTypeLabel(payment)}</p>
          <p className="text-xs text-cream/50">{paymentOperatorLabel(payment)}</p>
        </div>
      )
    },
    {
      key: "amount",
      header: "Montant",
      sortKey: "amount",
      render: ({ payment }) => (
        <span className="font-semibold text-cream">{formatCurrency(payment.amount)}</span>
      )
    },
    {
      key: "status",
      header: "Statut",
      sortKey: "status",
      render: ({ payment }) => (
        <TableBadge tone={paymentStatus[payment.status].tone}>
          {paymentStatus[payment.status].label}
        </TableBadge>
      )
    }
  ];

  return (
    <div>
      <ClientPageHeader title="Paiements" description="L'historique de vos règlements en ligne." />

      <DataTable
        {...table}
        title="Historique des paiements"
        columns={columns}
        rowKey={({ payment }) => payment.id}
        loading={loading}
        searchPlaceholder="Rechercher un paiement…"
        emptyTitle={data.length ? "Aucun résultat" : "Aucun paiement pour le moment"}
        emptyMessage={
          data.length
            ? "Modifiez votre recherche pour trouver ce que vous cherchez."
            : "Vos paiements de séjour et de prolongation apparaîtront ici."
        }
      />
    </div>
  );
}
