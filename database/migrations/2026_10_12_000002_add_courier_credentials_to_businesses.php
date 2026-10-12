<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            // One encrypted JSON blob per seller:
            //   { "steadfast": {...}, "pathao": {...}, "redx": {...} }
            // Encrypted by the `encrypted:array` cast on Business, so the
            // column holds ciphertext only. A text column leaves room for it.
            $table->text('courier_credentials')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('courier_credentials');
        });
    }
};
