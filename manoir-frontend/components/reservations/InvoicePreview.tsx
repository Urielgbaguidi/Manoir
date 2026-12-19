"use client";

import { Download, FileText } from "lucide-react";
import { useEffect, useState } from "react";
import Modal, { ModalActions, ModalButton } from "@/components/ui/Modal";
import { useToast } from "@/context/ToastContext";
import { api, type Reservation, type StayVoucher } from "@/lib/api";
import { formatCurrency, saveBlob } from "@/lib/reservationDisplay";
import PdfPages, { PreviewSpinner } from "./PdfPages";
import { errorMessage } from "./useIdempotentIntent";

type PdfFile = { blob: Blob; filename: string };

export type PreviewedInvoice = {
  title: string;
  description?: string;
  load: () => Promise<PdfFile>;
};

/** Facture d'un client, ouverte depuis l'administration. */
export const adminVoucherPreview = (
  voucher: StayVoucher,
  reservation: Reservation
): PreviewedInvoice => ({
  title: `Facture ${voucher.number}`,
  description: `${reservation.user?.name || "Client inconnu"}, ${formatCurrency(voucher.amount)}`,
  load: () => api.downloadAdminVoucherPdf(voucher.id)
});

/** Aperçu d'une facture dans la page, avec le bouton pour la télécharger. */
export default function InvoicePreview({
  invoice,
  onClose
}: {
  /** Facture affichée ; null = fenêtre fermée. */
  invoice: PreviewedInvoice | null;
  onClose: () => void;
}) {
  const { showToast } = useToast();
  const [file, setFile] = useState<PdfFile | null>(null);

  useEffect(() => {
    setFile(null);
    if (!invoice) return;
    let cancelled = false;
    invoice
      .load()
      .then((loaded) => {
        if (!cancelled) setFile(loaded);
      })
      .catch((error) => {
        if (cancelled) return;
        showToast(errorMessage(error, "Impossible d'ouvrir cette facture."), "error");
        onClose();
      });
    return () => {
      cancelled = true;
    };
  }, [invoice, onClose, showToast]);

  return (
    <Modal
      open={invoice !== null}
      onClose={onClose}
      icon={FileText}
      title={invoice?.title}
      description={invoice?.description}
      maxWidth="max-w-3xl"
    >
      {file ? (
        <PdfPages blob={file.blob} label={`Aperçu : ${invoice?.title ?? "facture"}`} />
      ) : (
        <div className="relative min-h-[50vh]">
          <PreviewSpinner />
        </div>
      )}
      <ModalActions>
        <ModalButton variant="secondary" onClick={onClose}>
          Fermer
        </ModalButton>
        <ModalButton
          variant="success"
          disabled={!file}
          onClick={() => file && saveBlob(file.blob, file.filename)}
        >
          <Download size={17} /> Télécharger
        </ModalButton>
      </ModalActions>
    </Modal>
  );
}
