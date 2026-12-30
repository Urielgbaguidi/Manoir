import type { ActivityType, Payment, ReservationStatus, StayExtensionStatus } from "@/lib/api";
import {
  categoryLabels,
  extensionStatusLabels,
  formatCurrency,
  formatDateTime,
  formatDay,
  paymentStatus,
  statusLabels
} from "@/lib/reservationDisplay";

export const activityTypeLabels: Record<ActivityType, string> = {
  RESERVATION: "Réservation",
  PROLONGATION: "Prolongation",
  PAIEMENT: "Paiement",
  AVIS: "Avis",
  APPARTEMENT: "Appartement",
  CATEGORIE: "Catégorie",
  COMPTE: "Compte",
  INVITATION: "Invitation"
};

const fieldLabels: Record<string, string> = {
  room_id: "Appartement",
  check_in: "Arrivée",
  check_out: "Départ",
  guests: "Voyageurs",
  stay_amount: "Montant du séjour",
  status: "Statut",
  admin_notes: "Message de l'équipe",
  special_requests: "Demande spéciale",
  cancellation_reason: "Motif d'annulation",
  requested_check_out: "Nouveau départ demandé",
  nights: "Nuits",
  amount: "Montant",
  provider: "Prestataire",
  invoice_number: "Facture",
  rating: "Note",
  comment: "Commentaire",
  hidden_at: "Masqué le",
  name: "Nom",
  apartment_number: "Numéro",
  type: "Catégorie",
  description: "Description",
  max_occupants: "Voyageurs maximum",
  base_price: "Prix par nuit",
  deposit: "Acompte",
  images: "Photos",
  videos: "Vidéos",
  equipments: "Équipements",
  label: "Nom",
  short_description: "Description courte",
  full_description: "Description complète",
  price_per_night: "Prix par nuit",
  deposit_per_day: "Acompte par jour",
  is_blocked: "Réservations bloquées",
  email: "E-mail",
  first_name: "Prénom",
  last_name: "Nom",
  expires_at: "Valable jusqu'au",
  phone: "Téléphone",
  country: "Pays",
  is_admin: "Administrateur",
  is_super_admin: "Super administrateur",
  two_factor_confirmed_at: "Double authentification activée le"
};

const AMOUNTS = [
  "stay_amount",
  "amount",
  "base_price",
  "deposit",
  "price_per_night",
  "deposit_per_day"
];
const DAYS = ["check_in", "check_out", "requested_check_out"];
const MOMENTS = ["hidden_at", "expires_at", "two_factor_confirmed_at"];

export const activityFieldLabel = (field: string) => fieldLabels[field] ?? field;

function statusLabel(value: string, type: ActivityType | null): string {
  if (type === "PAIEMENT") return paymentStatus[value as Payment["status"]]?.label ?? value;
  if (type === "PROLONGATION") return extensionStatusLabels[value as StayExtensionStatus] ?? value;
  if (type === "APPARTEMENT") return value === "available" ? "Actif" : "Inactif";
  return statusLabels[value as ReservationStatus] ?? value;
}

/** Valeur notée au journal, écrite comme ailleurs dans l'administration. */
export function activityValue(field: string, value: unknown, type: ActivityType | null): string {
  if (value === null || value === undefined || value === "") return "Vide";
  if (field === "images" || field === "videos") {
    const count = Array.isArray(value) ? value.length : 0;
    const word = field === "images" ? "photo" : "vidéo";
    return `${count} ${word}${count > 1 ? "s" : ""}`;
  }
  if (Array.isArray(value)) return value.map(String).join(", ") || "Vide";
  if (typeof value === "boolean") return value ? "Oui" : "Non";
  if (field === "status") return statusLabel(String(value), type);
  if (field === "type") return categoryLabels[String(value)] ?? String(value);
  if (field === "room_id") return `N°${String(value)}`;
  if (AMOUNTS.includes(field)) return formatCurrency(Number(value));
  if (DAYS.includes(field)) return formatDay(String(value));
  if (MOMENTS.includes(field)) return formatDateTime(String(value));
  return String(value);
}
