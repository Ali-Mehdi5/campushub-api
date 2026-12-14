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
    Schema::create('notices', function (Blueprint $table) {
        $table->id();
        $table->string('tag', 40)->default('EXAMINATION');
        $table->string('date_label', 60)->default('Session 2026–2027');
        $table->string('title');
        $table->text('detail');
        $table->string('link_url')->nullable();
        $table->timestamps();
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notices');
    }
};
