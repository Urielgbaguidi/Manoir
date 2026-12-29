<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleBroken;
use Illuminate\Http\JsonResponse;

abstract class Controller
{
    /**
     * Reponse JSON d'un refus metier leve par une Action.
     *
     * @param  array<string, mixed>  $details  donnees utiles au site, jointes au message
     */
    protected function refusal(BusinessRuleBroken $refusal, int $status = 422, array $details = []): JsonResponse
    {
        return response()->json(['message' => $refusal->getMessage(), ...$details], $status);
    }
}
