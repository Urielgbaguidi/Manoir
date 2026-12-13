<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Envoi de webhook FeexPay, conserve pour la deduplication et l'audit.
 *
 * Le `delivery_id` est fourni par FeexPay et reste identique lors des
 * nouvelles tentatives : il sert de cle d'idempotence.
 */
class FeexPayWebhookDelivery extends Model
{
    protected $table = 'feexpay_webhook_deliveries';

    protected $fillable = [
        'delivery_id',
        'event',
        'reference',
        'status',
        'payload',
        'received_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
