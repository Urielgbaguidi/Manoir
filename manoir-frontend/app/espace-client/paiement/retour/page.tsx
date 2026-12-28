"use client";

import { CheckCircle2, Clock, RefreshCw, XCircle } from "lucide-react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { Suspense, useCallback, useEffect, useRef, useState } from "react";
import VoucherButton from "@/components/reservations/VoucherButton";
import { ClientPageHeader } from "@/components/dashboard/client/ClientShell";
import { api, type PaymentResult } from "@/lib/api";
import { clearPendingFeexPay, readPendingFeexPay, safeReference } from "@/lib/feexpaySdk";
import { formatCurrency } from "@/lib/reservationDisplay";

/** Vérification répétée le temps que FeexPay conclue (fraude, 3-D Secure…). */
const POLL_INTERVAL_MS = 4000;
const POLL_DURATION_MS = 90 * 1000;

type State = "checking" | "success" | "refund" | "failed" | "pending" | "error";

/**
 * Retour depuis FeexPay (`callback_url` du SDK) : après une carte, ou après
 * un Mobile Money réussi.
 *
 * Le paramètre `status` de l'URL peut être modifié par le client : il est
 * ignoré. Le serveur vérifie le paiement auprès de FeexPay (LIVE).
 */
function PaymentReturn() {
  const searchParams = useSearchParams();
  const [state, setState] = useState<State>("checking");
  const [result, setResult] = useState<PaymentResult | null>(null);
  const timer = useRef<number | null>(null);
  const mounted = useRef(true);

  const check = useCallback(async () => {
    // Paiement mémorisé avant la redirection ; sinon l'URL. FeexPay peut
    // ajouter `?ref=` à une URL qui a déjà un `?` : lecture tolérante.
    const pending = readPendingFeexPay();
    const paymentId = pending?.paymentId ?? Number.parseInt(searchParams.get("payment") ?? "", 10);
    const urlRef = /[?&]ref=([A-Za-z0-9_-]{1,100})/.exec(window.location.search)?.[1];
    const reference = safeReference(urlRef) ?? pending?.reference ?? null;

    if (!Number.isInteger(paymentId) || paymentId <= 0) {
      setState("error");
      return;
    }
    if (timer.current) window.clearTimeout(timer.current);
    setState("checking");
    const until = Date.now() + POLL_DURATION_MS;

    const tick = async () => {
      try {
        // La référence annoncée est contrôlée par le serveur.
        const response = await api.verifyPayment(
          paymentId,
          reference,
          pending?.outcome,
          pending?.network
        );
        if (!mounted.current) return;
        setResult(response);
        if (response.payment.status === "success") {
          clearPendingFeexPay();
          return setState("success");
        }
        if (response.payment.status === "to_refund") {
          clearPendingFeexPay();
          return setState("refund");
        }
        if (response.payment.status === "failed") {
          clearPendingFeexPay();
          return setState("failed");
        }
      } catch {
        // Coupure ponctuelle : nouvel essai au prochain passage.
      }
      if (!mounted.current) return;
      if (Date.now() < until) {
        timer.current = window.setTimeout(() => void tick(), POLL_INTERVAL_MS);
      } else {
        setState("pending");
      }
    };

    await tick();
  }, [searchParams]);

  useEffect(() => {
    mounted.current = true;
    void check();
    return () => {
      mounted.current = false;
      if (timer.current) window.clearTimeout(timer.current);
    };
  }, [check]);

  const reservationId = result?.payment.reservation_id;
  const backHref = reservationId
    ? `/espace-client/reservations?reservation=${reservationId}`
    : "/espace-client/reservations";

  return (
    <div className="mx-auto max-w-xl">
      <ClientPageHeader title="Votre paiement" />

      <div className="space-y-5 rounded-2xl border border-gold/20 bg-white/5 p-6">
        {state === "checking" && (
          <p className="flex items-center gap-3 text-sm text-cream/80">
            <span
              aria-hidden
              className="inline-block size-5 animate-spin rounded-full border-[3px] border-gold/25 border-t-gold"
            />
            Vérification de votre paiement auprès de FeexPay…
          </p>
        )}

        {state === "success" && result && (
          <>
            <p className="flex items-center gap-2 text-sm font-semibold text-olive-light">
              <CheckCircle2 size={18} /> Paiement de {formatCurrency(result.payment.amount)}{" "}
              confirmé.
            </p>
            {result.voucher && (
              <VoucherButton
                voucherId={result.voucher.id}
                label={`Télécharger le Bon de Séjour ${result.voucher.number}`}
              />
            )}
          </>
        )}

        {state === "refund" && result && (
          <p className="flex items-start gap-2 rounded-2xl border border-gold/15 bg-white/5 p-4 text-sm font-semibold text-cream">
            <XCircle size={18} className="shrink-0 text-terracotta-light" /> {result.message}
          </p>
        )}

        {state === "failed" && (
          <p className="flex items-start gap-2 rounded-2xl border border-gold/15 bg-white/5 p-4 text-sm font-semibold text-cream">
            <XCircle size={18} className="shrink-0 text-terracotta-light" /> Le paiement n&apos;a
            pas abouti. Aucun montant n&apos;a été validé : vous pouvez réessayer depuis votre
            réservation.
          </p>
        )}

        {state === "pending" && (
          <div className="space-y-3 text-sm text-cream/75">
            <p className="flex items-start gap-2">
              <Clock size={18} className="mt-0.5 shrink-0 text-gold-light" /> Votre paiement est
              encore en cours de vérification chez FeexPay. Revenez dans un instant.
            </p>
            <button
              type="button"
              onClick={() => void check()}
              className="inline-flex items-center gap-2 rounded-full border border-gold/30 px-5 py-2.5 text-xs font-semibold text-cream/80 hover:border-gold/60"
            >
              <RefreshCw size={14} /> Vérifier à nouveau
            </button>
          </div>
        )}

        {state === "error" && (
          <p className="text-sm text-cream/75">
            Ce lien de retour n&apos;est pas valide. Retrouvez l&apos;état de votre paiement dans
            vos réservations.
          </p>
        )}

        <Link
          href={backHref}
          className="inline-flex rounded-xl border border-gold/20 px-6 py-3 text-xs font-bold text-cream hover:border-gold/50"
        >
          Retour à ma réservation
        </Link>
      </div>
    </div>
  );
}

export default function PaymentReturnPage() {
  // useSearchParams impose une frontière Suspense en export statique.
  return (
    <Suspense fallback={null}>
      <PaymentReturn />
    </Suspense>
  );
}
