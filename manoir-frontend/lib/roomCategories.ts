export type RoomCategoryKey = "vip" | "deux_chambres" | "une_chambre";

/**
 * Adresse, nom et photo des trois catégories. Les adresses sont nécessaires à
 * la génération des pages statiques. Les prix et les descriptions ne figurent
 * pas ici : ils viennent toujours de la base, par l'API.
 */
export const ROOM_CATEGORIES: ReadonlyArray<{
  type: RoomCategoryKey;
  slug: string;
  label: string;
  image: string;
}> = [
  {
    type: "vip",
    slug: "appartement-vip",
    label: "Appartement VIP",
    image: "/assets/rooms/room1.jpg"
  },
  {
    type: "deux_chambres",
    slug: "appartement-2-chambres",
    label: "Appartement 2 Chambres",
    image: "/assets/rooms/room2.jpg"
  },
  {
    type: "une_chambre",
    slug: "appartement-1-chambre",
    label: "Appartement 1 Chambre",
    image: "/assets/rooms/room4.jpg"
  }
];
