<?php

namespace App\Models\Concerns;

use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Note au journal d'activite la creation, la modification et la suppression du
 * modele, avec leur auteur.
 *
 * Le modele declare LOGGED_ATTRIBUTES, la liste blanche des attributs notes :
 * jamais de mot de passe, de jeton, de secret ni de reponse d'un prestataire.
 * Une mise a jour groupee (`Model::query()->update()`) n'est pas notee.
 */
trait TracksActivity
{
    use LogsActivity {
        attributeValuesToBeLogged as private packageValuesToBeLogged;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(self::LOGGED_ATTRIBUTES)
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /**
     * Le paquet relit la ligne en base : sur un modele tout juste cree, les
     * valeurs par defaut des colonnes passeraient pour des changements.
     *
     * @return array<string, array<string, mixed>>
     */
    public function attributeValuesToBeLogged(string $processingEvent): array
    {
        $values = $this->packageValuesToBeLogged($processingEvent);

        return $processingEvent === 'updated'
            ? array_map(fn (array $side) => array_intersect_key($side, $this->getDirty()), $values)
            : $values;
    }
}
