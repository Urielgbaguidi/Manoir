"use client";

import { useEffect, useRef, useState } from "react";

/** Netteté suffisante sans saturer la mémoire des téléphones. */
const MAX_PAGE_WIDTH = 1800;

/**
 * Affiche les pages d'un PDF dans la page. Le rendu passe par pdf.js et non
 * par une iframe : les navigateurs de téléphone n'affichent pas les PDF en
 * iframe. La bibliothèque n'est chargée qu'à l'ouverture d'un aperçu.
 */
export default function PdfPages({ blob, label }: { blob: Blob; label: string }) {
  const container = useRef<HTMLDivElement>(null);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");

  useEffect(() => {
    let cancelled = false;
    let release = () => {};
    setState("loading");

    const render = async () => {
      const pdfjs = await import("pdfjs-dist/legacy/build/pdf.mjs");
      const data = new Uint8Array(await blob.arrayBuffer());
      if (cancelled) return;

      const port = new Worker(
        new URL("pdfjs-dist/legacy/build/pdf.worker.min.mjs", import.meta.url),
        { type: "module" }
      );
      // Les types de pdf.js déclarent `port` à null par erreur.
      const worker = new pdfjs.PDFWorker({ port: port as unknown as null });
      const task = pdfjs.getDocument({ data, worker, isEvalSupported: false });
      release = () => {
        void task.destroy().finally(() => {
          worker.destroy();
          port.terminate();
        });
      };

      const pdf = await task.promise;
      const target = container.current;
      if (cancelled || !target) return;
      const width = Math.min(
        target.clientWidth * Math.max(window.devicePixelRatio || 1, 1.5),
        MAX_PAGE_WIDTH
      );

      const pages: HTMLCanvasElement[] = [];
      for (let number = 1; number <= pdf.numPages; number++) {
        const page = await pdf.getPage(number);
        const viewport = page.getViewport({
          scale: width / page.getViewport({ scale: 1 }).width
        });
        const canvas = document.createElement("canvas");
        const canvasContext = canvas.getContext("2d");
        if (!canvasContext) throw new Error("Canvas indisponible");
        canvas.width = Math.floor(viewport.width);
        canvas.height = Math.floor(viewport.height);
        canvas.className = "block h-auto w-full bg-white";
        await page.render({ canvasContext, viewport }).promise;
        if (cancelled) return;
        pages.push(canvas);
      }
      target.replaceChildren(...pages);
      setState("ready");
    };

    render().catch(() => {
      if (!cancelled) setState("error");
    });

    return () => {
      cancelled = true;
      release();
    };
  }, [blob]);

  return (
    <div className="relative min-h-[50vh]">
      <div
        ref={container}
        role="img"
        aria-label={label}
        className="divide-y divide-[#EADBCD] overflow-hidden rounded-xl border border-[#EADBCD]"
      />
      {state === "loading" && <PreviewSpinner />}
      {state === "error" && (
        <p role="alert" className="absolute inset-0 grid place-items-center text-sm text-[#6B5A4E]">
          L&apos;aperçu ne s&apos;affiche pas sur cet appareil. Téléchargez la facture.
        </p>
      )}
    </div>
  );
}

export function PreviewSpinner() {
  return (
    <div role="status" className="absolute inset-0 grid place-items-center">
      <span className="size-9 animate-spin rounded-full border-[3px] border-[#8B5A2B] border-t-transparent" />
      <span className="sr-only">Chargement de l&apos;aperçu</span>
    </div>
  );
}
