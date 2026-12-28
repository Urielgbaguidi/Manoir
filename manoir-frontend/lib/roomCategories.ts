export type RoomCategoryKey = "vip" | "deux_chambres" | "une_chambre";

/**
 * Adresse, nom, photo et description courte des trois catégories. Les adresses
 * sont nécessaires à la génération des pages statiques. La description
 * s'affiche sans attendre l'API, puis le texte de la base la remplace dès sa
 * réponse : garder ces textes identiques à ceux de la base. Les prix ne
 * figurent pas ici : ils viennent toujours de la base.
 */
export const ROOM_CATEGORIES: ReadonlyArray<{
  type: RoomCategoryKey;
  slug: string;
  label: string;
  image: string;
  description: string;
}> = [
  {
    type: "vip",
    slug: "appartement-vip",
    label: "Appartement VIP",
    image: "/assets/rooms/room1.jpg",
    description: "Deux appartements VIP distincts, chacun avec sa galerie et son prix par nuit."
  },
  {
    type: "deux_chambres",
    slug: "appartement-2-chambres",
    label: "Appartement 2 Chambres",
    image: "/assets/rooms/room2.jpg",
    description:
      "Un appartement spacieux pensé pour les familles et les groupes, avec deux chambres, salon confortable et cuisine équipée."
  },
  {
    type: "une_chambre",
    slug: "appartement-1-chambre",
    label: "Appartement 1 Chambre",
    image: "/assets/rooms/room4.jpg",
    description:
      "Un cocon élégant et fonctionnel pour deux personnes, parfait pour un séjour calme, simple et soigné."
  }
];
