<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** API murojaatlari jurnali: kim, qachon, qaysi manzil, natija (rad etilganlari ham). */
class ApiRequestLog extends Model
{
    public $timestamps = false;

    protected $fillable = ['api_client_id', 'method', 'path', 'query', 'status', 'rows', 'duration_ms', 'ip', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }
}
