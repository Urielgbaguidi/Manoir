/** Mot associé à chaque note, de 1 à 5 étoiles. */
export const RATING_LABELS = ["Très décevant", "Décevant", "Correct", "Très bien", "Excellent"];

export const ratingLabel = (rating: number) =>
  RATING_LABELS[Math.min(5, Math.max(1, Math.round(rating))) - 1];

/** « 4,6 » ; une note ronde reste « 5 ». */
export const formatRating = (rating: number) =>
  rating.toLocaleString("fr-FR", { maximumFractionDigits: 1 });
