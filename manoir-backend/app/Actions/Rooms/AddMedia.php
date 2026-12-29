<?php

declare(strict_types=1);

namespace App\Actions\Rooms;

use App\Models\Room;
use App\Models\RoomCategory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Ajout d'une photo ou d'une video a un appartement ou a une categorie.
 */
final readonly class AddMedia
{
    /**
     * Enregistre le fichier et ajoute son adresse a la liste du modele.
     *
     * @param  'images'|'videos'  $kind
     * @param  string  $host  hote ajoute aux adresses relatives du disque public
     */
    public function handle(Room|RoomCategory $model, string $kind, UploadedFile $file, string $folder, string $host): string
    {
        $url = Storage::url($file->store("{$folder}/{$kind}", 'public'));

        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            $url = $host.$url;
        }

        // Liste relue sous verrou : deux envois au meme moment s'effaceraient
        // l'un l'autre.
        DB::transaction(function () use ($model, $kind, $url): void {
            $locked = $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();

            $locked->update([$kind => [...($locked->{$kind} ?? []), $url]]);
        }, attempts: 3);

        return $url;
    }
}
