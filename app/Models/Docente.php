<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Facturacion;

class Docente extends Model
{
    protected $fillable = [
        'nombre',
        'apellidos',
        'ci',
        'estado',
        'tipo_compra',
        // NIT Verification fields
        'nit',
        'enlace_verificacion_nit',
        'nit_documento_path',
        'estado_nit',
        'ultima_verificacion_nit',
    ];

    protected $casts = [
        'ultima_verificacion_nit' => 'datetime',
    ];

    public function facturacions()
    {
        return $this->hasMany(Facturacion::class);
    }

    /**
     * Returns true if the docente can upload invoices based on their NIT status.
     * - VERIFICADO  → allowed
     * - PENDIENTE   → allowed (with warning)
     * - null        → blocked (must upload NIT document first)
     * - INVALIDO    → blocked
     */
    public function puedeSubirFactura(): bool
    {
        return in_array($this->estado_nit, ['VERIFICADO', 'PENDIENTE']);
    }
}
