<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platos', function (Blueprint $table) {
            $table->boolean('destacado')->default(false)->after('disponible');
            $table->unsignedInteger('destacado_posicion')->nullable()->after('destacado');
        });
    }

    public function down(): void
    {
        Schema::table('platos', function (Blueprint $table) {
            $table->dropColumn(['destacado', 'destacado_posicion']);
        });
    }
};
