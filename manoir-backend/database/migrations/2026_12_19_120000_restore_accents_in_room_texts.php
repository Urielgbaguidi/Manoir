<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Remet les accents dans les textes d'origine des catégories et des
 * appartements. Seuls les textes encore identiques à ceux d'origine changent :
 * ceux que l'administration a réécrits sont conservés.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replace($this->texts());
    }

    public function down(): void
    {
        $this->replace(array_map('array_flip', $this->texts()));
    }

    /**
     * @param  array<string, array<string, string>>  $texts
     */
    private function replace(array $texts): void
    {
        foreach ($texts as $target => $replacements) {
            [$table, $column] = explode('.', $target);

            foreach ($replacements as $from => $to) {
                // Comparaison binaire : la collation MySQL ignore les accents.
                DB::table($table)
                    ->whereRaw("BINARY {$column} = ?", [$from])
                    ->update([$column => $to, 'updated_at' => now()]);
            }
        }
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function texts(): array
    {
        return [
            'room_categories.rank_label' => [
                'Categorie 1' => 'Catégorie 1',
                'Categorie 2' => 'Catégorie 2',
                'Categorie 3' => 'Catégorie 3',
            ],
            'room_categories.short_description' => [
                // Sans montant : le prix affiché vient de la colonne du prix.
                'Deux appartements VIP distincts, avec galeries propres et prix differencies a partir de 30 000 F.' => 'Deux appartements VIP distincts, chacun avec sa galerie et son prix par nuit.',
                'Un appartement spacieux pense pour les familles et les groupes, avec deux chambres, salon confortable et cuisine equipee.' => 'Un appartement spacieux pensé pour les familles et les groupes, avec deux chambres, salon confortable et cuisine équipée.',
                'Un cocon elegant et fonctionnel pour deux personnes, parfait pour un sejour calme, simple et soigne.' => 'Un cocon élégant et fonctionnel pour deux personnes, parfait pour un séjour calme, simple et soigné.',
            ],
            'room_categories.full_description' => [
                "La categorie VIP reunit deux appartements distincts du Manoir. Chaque appartement dispose de sa propre galerie, de ses videos et d'un niveau de confort exclusif." => "La catégorie VIP réunit deux appartements distincts du Manoir. Chaque appartement dispose de sa propre galerie, de ses vidéos et d'un niveau de confort exclusif.",
                'Les Appartements 2 Chambres offrent un bel equilibre entre espace, confort et fonctionnalite. Chaque unite propose deux chambres separees, un salon convivial, une cuisine equipee et des espaces pratiques.' => 'Les Appartements 2 Chambres offrent un bel équilibre entre espace, confort et fonctionnalité. Chaque unité propose deux chambres séparées, un salon convivial, une cuisine équipée et des espaces pratiques.',
                "Les Appartements 1 Chambre privilegient l'intimite et la fluidite du quotidien. Ils combinent une chambre confortable, un salon agreable et une kitchenette moderne." => "Les Appartements 1 Chambre privilégient l'intimité et la fluidité du quotidien. Ils combinent une chambre confortable, un salon agréable et une kitchenette moderne.",
            ],
            'rooms.description' => [
                'Appartement VIP 3 du Manoir, pense pour un sejour intime avec finitions premium, salon elegant et galerie propre a cet appartement.' => 'Appartement VIP 3 du Manoir, pensé pour un séjour intime avec finitions premium et salon élégant.',
                'Appartement VIP 7 du Manoir, plus exclusif, avec ambiance feutree, confort renforce et galerie dediee.' => 'Appartement VIP 7 du Manoir, plus exclusif, avec ambiance feutrée et confort renforcé.',
                'Appartement 2 Chambres du Manoir. Le numero exact est attribue automatiquement selon les disponibilites.' => 'Appartement 2 Chambres du Manoir. Le numéro exact est attribué automatiquement selon les disponibilités.',
                'Appartement 1 Chambre du Manoir. Le numero exact est attribue automatiquement selon les disponibilites.' => 'Appartement 1 Chambre du Manoir. Le numéro exact est attribué automatiquement selon les disponibilités.',
            ],
        ];
    }
};
