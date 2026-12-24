import { cn } from "@/lib/utils";

type CountryFlagProps = {
  /** Code ISO 3166-1 alpha-2 (ou indicatif pays déjà normalisé). */
  code: string;
  className?: string;
};

/**
 * Drapeau image : rendu fiable sur tous les OS, contrairement aux emojis.
 *
 * Images servies par le site (/public/flags), sans appel à un service externe.
 * Elles viennent de flagcdn.com (domaine public), sauf deux territoires :
 * - AC, île de l'Ascension (+247) : flag-icons (MIT) ;
 * - TA, Tristan da Cunha (+290) : Wikimedia Commons (domaine public).
 *   (Le drapeau « sh-ta » de flag-icons reprend par erreur l'écusson de
 *   Sainte-Hélène, d'où cette autre source.)
 */
export default function CountryFlag({ code, className }: CountryFlagProps) {
  const iso = code.toLowerCase();

  return (
    // eslint-disable-next-line @next/next/no-img-element
    <img
      src={`/flags/w40-${iso}.png`}
      srcSet={`/flags/w80-${iso}.png 2x`}
      width={22}
      height={16}
      alt=""
      loading="lazy"
      decoding="async"
      className={cn(
        "h-4 w-[22px] shrink-0 rounded-[3px] object-cover ring-1 ring-black/15",
        className
      )}
    />
  );
}
