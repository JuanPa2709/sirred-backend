<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Adds NIT verification fields to the docentes table.
     */
    public function up(): void
    {
        Schema::table('docentes', function (Blueprint $table) {
            // NIT number extracted from document (e.g. 9465510012)
            $table->string('nit')->nullable()->after('tipo_compra');

            // URL from SIAT QR code - used for re-verification on every search
            $table->string('enlace_verificacion_nit', 1000)->nullable()->after('nit');

            // Path to the uploaded NIT document image/PDF
            $table->string('nit_documento_path')->nullable()->after('enlace_verificacion_nit');

            // NIT verification state: null=not submitted, VERIFICADO, PENDIENTE, INVALIDO
            $table->string('estado_nit')->nullable()->after('nit_documento_path');

            // Timestamp of last SIAT verification attempt
            $table->timestamp('ultima_verificacion_nit')->nullable()->after('estado_nit');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('docentes', function (Blueprint $table) {
            $table->dropColumn([
                'nit',
                'enlace_verificacion_nit',
                'nit_documento_path',
                'estado_nit',
                'ultima_verificacion_nit',
            ]);
        });
    }
};
