<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->char('iso_code', 3)->primary()->comment('ISO 4217 alphabetic code');
            $table->char('iso_numeric', 3)->nullable()->comment('ISO 4217 numeric code');
            $table->string('name');
            $table->string('symbol')->nullable()->comment('Local symbol');
            $table->string('type');
            $table->date('start_date');
            $table->date('end_date');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('currencies');
    }
};
